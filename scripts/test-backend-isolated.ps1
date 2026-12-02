<#
  Runs the backend test suite against a TEMPORARY PostgreSQL that is created
  and destroyed by this script. It does not need (or read) the real .env.

  It also plays "attacker": it injects fake real-looking secrets and the
  development database name into the test container, so the tests can prove
  that phpunit.xml overrides them.

  Usage:  powershell -ExecutionPolicy Bypass -File scripts\test-backend-isolated.ps1 [extra test args]
#>
$ErrorActionPreference = 'Stop'
$TestArgs = $args
$root = Split-Path -Parent $PSScriptRoot
$net = 'novax-chat-tmp-net'
$db  = 'novax-chat-tmp-pg'

try {
    docker network create $net | Out-Null
    # Same setup as docker-compose.yml: superuser "postgres" for init only,
    # app role "chat" (not a superuser) owns the databases.
    docker run -d --name $db --network $net `
        -e POSTGRES_USER=postgres -e POSTGRES_DB=postgres -e POSTGRES_PASSWORD=throwaway-test-only `
        -e APP_DB_USER=chat -e APP_DB_PASSWORD=throwaway-test-only -e APP_DB_NAME=chat `
        -v "${root}/docker/postgres/init:/docker-entrypoint-initdb.d:ro" `
        postgres:16-alpine | Out-Null

    $ready = $false
    for ($i = 0; $i -lt 60; $i++) {
        docker exec $db pg_isready -U chat -d chat_testing 2>$null | Out-Null
        if ($LASTEXITCODE -eq 0) { $ready = $true; break }
        Start-Sleep -Milliseconds 750
    }
    if (-not $ready) { throw 'Temporary database did not start.' }

    docker run --rm --network $net -v "${root}/backend:/var/www/backend" `
        -e DB_HOST=$db -e DB_USERNAME=chat -e DB_PASSWORD=throwaway-test-only `
        -e DB_DATABASE=chat `
        -e DEEPSEEK_API_KEY=sk-pretend-real-key-must-be-blanked `
        -e PUSHER_APP_SECRET=pretend-real-secret-must-be-blanked `
        -e APP_KEY=base64:cHJldGVuZC1yZWFsLWtleS1tdXN0LWJlLXJlcGxhY2Vk `
        novax-chat-backend:dev php artisan test @TestArgs
    $code = $LASTEXITCODE
}
finally {
    # -v also removes the container's own data volume (otherwise each run
    # would leave an unnamed volume behind).
    docker rm -f -v $db 2>$null | Out-Null
    docker network rm $net 2>$null | Out-Null
    Write-Host 'Temporary database and network removed.'
}
exit $code
