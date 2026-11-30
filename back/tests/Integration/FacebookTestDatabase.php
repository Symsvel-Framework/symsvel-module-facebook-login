<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261130090000;
use DoctrineMigrations\Version20261130090001;
use DoctrineMigrations\Version20261130090002;
use DoctrineMigrations\Version20261130090004;
use DoctrineMigrations\Version20261130090005;
use Psr\Log\NullLogger;

/** Test-only helper; never drop an existing application table. */
final class FacebookTestDatabase
{
    private const MIGRATIONS = [
        'symsvel_facebook_login_attempts' => Version20261130090000::class,
        'symsvel_facebook_login_identities' => Version20261130090001::class,
        'symsvel_facebook_login_receipts' => Version20261130090004::class,
        'symsvel_facebook_login_fences' => Version20261130090005::class,
    ];
    private array $params;
    private ?string $path = null;
    private array $created = [];

    public function __construct(bool $shared = false)
    {
        $url = getenv('SYMSVEL_FACEBOOK_TEST_DATABASE_URL');
        if ($url !== false && $url !== '') {
            $this->params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql']))->parse($url);
            return;
        }
        if ($shared) {
            $path = tempnam(sys_get_temp_dir(), 'symsvel-facebook-');
            if ($path === false) {
                throw new \RuntimeException('Cannot create disposable SQLite file.');
            }
            $this->path = $path;
            $this->params = ['driver' => 'pdo_sqlite', 'path' => $path];
        } else {
            $this->params = ['driver' => 'pdo_sqlite', 'memory' => true];
        }
    }

    public function connect(): Connection
    {
        $db = DriverManager::getConnection($this->params);
        if ($db->getDatabasePlatform() instanceof SQLitePlatform) {
            $db->executeStatement('PRAGMA busy_timeout = 5000');
        }
        return $db;
    }

    public function migrate(Connection $db): void
    {
        $manager = $db->createSchemaManager();
        foreach (self::MIGRATIONS as $table => $migration) {
            if ($manager->tablesExist([$table])) {
                throw new \RuntimeException('Use an empty disposable Facebook Login test database.');
            }
        }
        require_once dirname(__DIR__, 3).'/Migration/Version20261130090000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261130090001.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261130090002.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261130090004.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261130090005.php';
        $schema = new Schema();
        foreach (self::MIGRATIONS as $migration) {
            (new $migration($db, new NullLogger()))->up($schema);
        }
        (new Version20261130090002($db, new NullLogger()))->up($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
            foreach (self::MIGRATIONS as $table => $migration) {
                if (!isset($this->created[$table]) && $manager->tablesExist([$table])) {
                    $this->created[$table] = $migration;
                }
            }
        }
    }

    public function clean(Connection $db): void
    {
        try {
            $manager = $db->createSchemaManager();
            foreach (array_reverse($this->created, true) as $table => $migration) {
                if (!$manager->tablesExist([$table])) {
                    continue;
                }
                $schema = $manager->introspectSchema();
                $target = clone $schema;
                (new $migration($db, new NullLogger()))->down($target);
                $diff = $manager->createComparator()->compareSchemas($schema, $target);
                foreach ($db->getDatabasePlatform()->getAlterSchemaSQL($diff) as $sql) {
                    $db->executeStatement($sql);
                }
                unset($this->created[$table]);
            }
        } finally {
            $db->close();
            if ($this->path !== null && is_file($this->path)) {
                unlink($this->path);
            }
        }
    }
}
