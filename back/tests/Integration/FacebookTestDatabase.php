<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261130090000;
use Psr\Log\NullLogger;

/** Test-only helper; never drop an existing application table. */
final class FacebookTestDatabase
{
    private const TABLE = 'symsvel_facebook_login_attempts';
    private array $params;
    private ?string $path = null;
    private bool $created = false;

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
        if ($db->createSchemaManager()->tablesExist([self::TABLE])) {
            throw new \RuntimeException('Use an empty disposable Facebook Login test database.');
        }
        require_once dirname(__DIR__, 3).'/Migration/Version20261130090000.php';
        $schema = new Schema();
        (new Version20261130090000($db, new NullLogger()))->up($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
            if ($db->createSchemaManager()->tablesExist([self::TABLE])) {
                $this->created = true;
            }
        }
    }

    public function clean(Connection $db): void
    {
        try {
            if ($this->created && $db->createSchemaManager()->tablesExist([self::TABLE])) {
                $schema = $db->createSchemaManager()->introspectSchema();
                $target = clone $schema;
                (new Version20261130090000($db, new NullLogger()))->down($target);
                $manager = $db->createSchemaManager();
                $diff = $manager->createComparator()->compareSchemas($schema, $target);
                foreach ($db->getDatabasePlatform()->getAlterSchemaSQL($diff) as $sql) {
                    $db->executeStatement($sql);
                }
                $this->created = false;
            }
        } finally {
            $db->close();
            if ($this->path !== null && is_file($this->path)) {
                unlink($this->path);
            }
        }
    }
}
