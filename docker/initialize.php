<?php

declare(strict_types=1);

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

try {
    $loadFixtures = $_SERVER['LOAD_DEMO_FIXTURES'] ?? '0';
    if (!in_array($loadFixtures, ['0', '1'], true)) {
        throw new RuntimeException('LOAD_DEMO_FIXTURES must be 0 or 1.');
    }
    if ($loadFixtures === '1' && !in_array($_SERVER['APP_ENV'], ['dev', 'test'], true)) {
        throw new RuntimeException('Demo fixtures require APP_ENV=dev or test. Disable them for production.');
    }

    $kernel = new Kernel($_SERVER['APP_ENV'], (bool) ($_SERVER['APP_DEBUG'] ?? false));
    $kernel->boot();
    $doctrine = $kernel->getContainer()->get('doctrine');
    $connection = $doctrine->getConnection();

    echo "Waiting for an authenticated PostgreSQL connection...\n";
    $deadline = microtime(true) + 60;
    while (true) {
        try {
            $connection->executeQuery('SELECT 1');
            break;
        } catch (Throwable) {
            $connection->close();
            if (microtime(true) >= $deadline) {
                throw new RuntimeException(
                    'Cannot connect to PostgreSQL. Check DATABASE_URL and the credentials used to initialize the volume. '
                    .'Changing POSTGRES_PASSWORD does not reset the password in an existing database volume.'
                );
            }
            sleep(2);
        }
    }

    // Serialize migrations and the empty-database check across app startups.
    $connection->executeStatement("SET lock_timeout = '60s'");
    $connection->executeQuery('SELECT pg_advisory_lock(33705, 2)');
    try {
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $run = static function (array $arguments) use ($application): void {
            $input = new ArrayInput($arguments + ['--no-interaction' => true]);
            $input->setInteractive(false);
            if ($application->run($input) !== 0) {
                throw new RuntimeException($arguments['command'].' failed; application startup stopped.');
            }
        };

        echo "Applying pending database migrations...\n";
        $run(['command' => 'doctrine:migrations:migrate']);

        if ($loadFixtures === '1') {
            // Inspect domain rows AFTER migration. Migration metadata alone must
            // not prevent retrying a previously interrupted initialization.
            $metadata = $doctrine->getManager()->getMetadataFactory()->getAllMetadata();
            if ($metadata === []) {
                throw new RuntimeException('No mapped entities found; refusing to load fixtures.');
            }

            $empty = true;
            foreach ($metadata as $entity) {
                $table = $connection->quoteIdentifier($entity->getTableName());
                if ($connection->fetchOne('SELECT 1 FROM '.$table.' LIMIT 1') !== false) {
                    $empty = false;
                    break;
                }
            }

            if ($empty) {
                echo "All domain tables are empty. Loading demonstration fixtures...\n";
                // The checked-empty database needs inserts only. No purge ever
                // runs; Doctrine's ORM executor wraps all fixtures in a transaction.
                $run(['command' => 'doctrine:fixtures:load', '--append' => true]);
            } else {
                echo "Existing domain data detected. Preserving it; fixtures skipped.\n";
            }
        } else {
            echo "Demo fixtures disabled.\n";
        }
    } finally {
        $connection->executeQuery('SELECT pg_advisory_unlock(33705, 2)');
    }
    $kernel->shutdown();
} catch (Throwable $exception) {
    fwrite(STDERR, 'Database initialization failed: '.$exception->getMessage().PHP_EOL);
    exit(1);
}
