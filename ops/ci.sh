#!/usr/bin/env bash
set -euo pipefail

trivy=aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36
cache=dyndns-trivy:/root/.cache/trivy
prefix=dyndns-ci-$$-$(date +%s)
app=$prefix:app
test_image=$prefix:test
cleanup() {
    docker rm -f "$prefix" >/dev/null 2>&1 || true
    docker image rm "$app" "$test_image" >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "Scanning tracked files, secrets and Docker configuration"
git archive HEAD | docker run --rm -i -v "$cache" --entrypoint sh "$trivy" -ec '
    mkdir /src
    tar -xf - -C /src
    trivy fs --no-progress --scanners vuln --severity HIGH,CRITICAL /src
    trivy fs --no-progress --scanners vuln,secret,misconfig --severity HIGH,CRITICAL --ignore-unfixed --exit-code 1 /src
'
npm audit --audit-level=high
git archive HEAD | docker build --target test -t "$test_image" -
docker run --rm -e APP_SECRET=test-secret -e HETZNER_DNS_API_TOKEN=test-token \
    -e DATABASE_URL=sqlite:////app/var/data/test.db "$test_image" sh -ec '
    composer validate --no-check-publish
    composer audit --locked
    php bin/console lint:container
    php bin/console lint:yaml config
    php bin/console lint:twig templates
    vendor/bin/phpstan analyse --level=10 --memory-limit=512M --no-progress
    php bin/phpunit
'
git archive HEAD | docker build --build-arg SECURITY_REFRESH="$(date -u +%F)" -t "$app" -
echo "Testing the production image with disposable SQLite storage"
docker run -d --cap-drop ALL --security-opt no-new-privileges --name "$prefix" -e APP_ENV=prod -e APP_SECRET=test-secret \
    -e HETZNER_DNS_API_TOKEN=test-token -e DATABASE_URL=sqlite:////app/var/data/app.db "$app"
for attempt in {1..30}; do
    if docker exec "$prefix" php -r 'exit(@file_get_contents("http://127.0.0.1/login") ? 0 : 1);'; then
        break
    fi
    sleep 1
done
docker logs "$prefix" --tail 15
docker exec "$prefix" php bin/console doctrine:schema:validate
docker exec "$prefix" php -r '
    $login = file_get_contents("http://127.0.0.1/login");
    if (!str_contains($login, "_csrf_token")) exit(1);
    $ctx = stream_context_create(["http" => ["ignore_errors" => true]]);
    $reply = file_get_contents("http://127.0.0.1/update?password=ci-log-marker", false, $ctx);
    if ($reply !== "badauth" || !str_contains(http_get_last_response_headers()[0], " 401 ")) exit(1);
'
access_log=$(docker logs "$prefix" 2>&1)
if [[ "$access_log" != *"GET /update HTTP/"* || "$access_log" == *ci-log-marker* ]]; then
    echo "Missing or unsafe /update access log" >&2
    exit 1
fi
echo "Scanning the production image"
docker save "$app" | docker run --rm -i -v "$cache" --entrypoint sh "$trivy" -ec '
    cat > /tmp/app.tar
    trivy image --input /tmp/app.tar --no-progress --scanners vuln --severity HIGH,CRITICAL
    echo "Blocking fixable vulnerabilities and exposed secrets"
    trivy image --input /tmp/app.tar --no-progress --scanners vuln,secret --severity HIGH,CRITICAL --ignore-unfixed --exit-code 1
'
