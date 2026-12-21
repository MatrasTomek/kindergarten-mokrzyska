<?php
declare(strict_types=1);

// Przywracanie kopii zapasowej (lokalnie przez Dockera; cała baza naraz):
//   docker compose run --rm --no-deps php php bin/restore-backup.php --env-file=.env.prod --archive=<plik.tar>
//     [--uploads-out=restore-uploads] [--confirm=<host>/<baza>] [--production]
// Bez --confirm tylko sprawdza archiwum, wypisuje plan i dokładną wartość --confirm=. Niczego nie zmienia.
// Z --confirm: usuwa obecne dane kolekcji z kopii, wstawia te z archiwum, wylogowuje wszystkich (sesje),
// a pliki rozpakowuje do --uploads-out (wgraj je potem FileZillą do /<folder>/uploads). APP_ENV=prod wymaga --production.

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$opts = getopt('', ['archive:', 'env-file:', 'uploads-out:', 'confirm:', 'production']);
foreach ($opts as $name => $value) {
    if (is_array($value)) {
        fwrite(STDERR, "Opcja --$name została podana więcej niż raz.\n");
        exit(1);
    }
}
$archive = $opts['archive'] ?? '';
if (!is_string($archive) || $archive === '') {
    fwrite(STDERR, "Użycie: php bin/restore-backup.php --archive=<plik.tar> [--env-file=.env] [--uploads-out=restore-uploads] [--confirm=<host>/<baza>] [--production]\n");
    exit(1);
}
$envFile = (string) ($opts['env-file'] ?? '.env');
$uploadsOut = (string) ($opts['uploads-out'] ?? 'restore-uploads');
$production = isset($opts['production']);

$env = $_SERVER;
try {
    Dotenv\Dotenv::createImmutable($root, $envFile)->load();
    $env = $_ENV + $_SERVER; // $_SERVER: zmienne z `docker run -e` (Dotenv ich nie nadpisuje)
    $config = App\Config::fromEnv($env);
    try {
        $db = App\Database::connect($config);
    } catch (Throwable $e) {
        throw App\Support\MongoUriRedactor::connectError($e, $config->mongoUri);
    }
    $service = new App\Backup\RestoreService($db, $config);

    if (!isset($opts['confirm'])) {
        $plan = $service->plan($archive);
        echo 'Baza docelowa: ', $plan['target'], ' (APP_ENV=', $config->env, ")\n";
        echo 'Kopia z: ', $plan['createdAt'], "\n";
        echo "Dokumenty do przywrócenia (obecne dane tych kolekcji zostaną usunięte):\n";
        foreach ($plan['collections'] as $collection => $count) {
            echo '  ', $collection, ': ', $count, "\n";
        }
        echo sprintf("Pliki z uploads: %d (%s MB) -> katalog %s\n", $plan['files'], number_format($plan['bytes'] / 1024 / 1024, 1, ',', ' '), $uploadsOut);
        if (is_dir($uploadsOut) && array_diff(scandir($uploadsOut) ?: [], ['.', '..']) !== []) {
            echo "UWAGA: katalog $uploadsOut nie jest pusty - przywracanie odmówi; wskaż inny przez --uploads-out.\n";
        }
        echo "Sesje zostaną usunięte (wszyscy zalogują się ponownie).\n\n";
        echo "Archiwum jest poprawne. Nic nie zostało zmienione. Aby przywrócić, uruchom ponownie z:\n";
        echo '  --confirm=', $plan['target'], $config->isProd() ? ' --production' : '', "\n";
        exit(0);
    }

    $result = $service->restore($archive, $uploadsOut, (string) $opts['confirm'], $production);
} catch (Throwable $e) {
    // Wyjątki sterownika potrafią zacytować cały MONGO_URI razem z hasłem.
    fwrite(STDERR, 'Przywracanie NIEUDANE: ' . App\Support\MongoUriRedactor::redact($e->getMessage(), (string) ($env['MONGO_URI'] ?? '')) . "\n");
    exit(1);
}

echo 'Przywrócono bazę ', $service->target(), ":\n";
foreach ($result['collections'] as $collection => $count) {
    echo '  ', $collection, ': ', $count, "\n";
}
echo sprintf("Pliki z uploads: %d w katalogu %s - wgraj je FileZillą do /<folder>/uploads.\n", $result['files'], $uploadsOut);
echo "Potem wgraj ponownie uploads/.htaccess z aktualnej paczki deploy/ (archiwum może mieć starszy).\n";
echo "Sesje usunięte, indeksy odtworzone.\n";
exit(0);
