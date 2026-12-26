<?php

namespace YesWiki\Admin\Service;

use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use YesWiki\Core\YesWikiInit;
use YesWiki\Core\YesWikiLoader;
use YesWiki\Kernel\Database\DumpRewriter;
use YesWiki\Kernel\Database\SqlDialectFactory;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\EnvFile;
use YesWiki\Kernel\Service\EnvFileNotWritten;
use YesWiki\Kernel\Service\EnvironmentConfiguration;
use YesWiki\Kernel\Service\Queue\QueueSchema;
use YesWiki\Kernel\Service\Queue\QueueTransport;
use YesWiki\Kernel\Service\SettingKinds;
use YesWiki\Kernel\Service\WikiSettings;
use YesWiki\Render\Service\LayoutService;
use YesWiki\Search\Message\ReindexContent;

/** Installing a wiki, with no HTTP in it. */
#[Exclude]
class InstallationService
{
    /** Legacy POST/config keys still accepted, mapped to their current names. */
    private const LEGACY_KEY_MAPPING = [
        'mysql_host' => 'db_host',
        'mysql_database' => 'db_database',
        'mysql_user' => 'db_user',
        'mysql_password' => 'db_password',
        'mysql_port' => 'db_port',
        'wakka_name' => 'yeswiki_name',
    ];

    private const TABLE_NAMES = ['pages', 'triples'];

    /** A database backup at this location (instance-relative) can be restored instead of the default content. */
    public const BACKUP_SQL_FILE = 'private/backups/content.sql';

    /** Where a wiki keeps its backup archives, instance-relative. */
    public const ARCHIVES_FOLDER = 'private/backups';

    /** SQLite databases always live at this instance-relative path. */
    private const SQLITE_DATABASE_PATH = 'private/yeswiki.db';

    /** @var array<string, mixed> */
    protected array $config;
    protected string $configFile;
    protected string $adminName = '';
    protected string $adminEmail = '';
    protected string $adminPassword = '';
    protected string $adminPasswordConf = '';
    /** @var string self::BACKUP_SQL_FILE, an archive under self::ARCHIVES_FOLDER, or 'default' */
    protected string $contentSQL = 'default';
    protected bool $restoreFiles = true;
    protected bool $rewriteUrls = true;
    protected bool $replaceExisting = false;
    private bool $restoredDatabase = false;

    /** @var \PDO|null */
    protected $dbLink;

    /** The driver's own message for the last failed execSqlTemplate(), for the error page. */
    private ?string $lastSqlError = null;

    /**
     * @var list<array{result: string, output: string}> every check already passed
     */
    protected array $messages = [];

    /**
     * @param array<string, mixed> $config     the configuration to install with, defaults and environment already applied
     * @param string               $configFile path of the yeswiki.config.php file to create
     */
    public function __construct(array $config, string $configFile)
    {
        $this->config = $config;
        $this->configFile = $configFile;
    }

    /** Who the first account belongs to. */
    public function withAdminAccount(string $name, string $email, string $password, ?string $passwordConfirmation = null): self
    {
        $this->adminName = $name;
        $this->adminEmail = $email;
        $this->adminPassword = $password;
        $this->adminPasswordConf = $passwordConfirmation ?? $password;

        return $this;
    }

    /** Install this backup's content instead of the default pages. */
    public function withContentFrom(string $contentSQL): self
    {
        $this->contentSQL = $contentSQL;

        return $this;
    }

    /** How to restore an archive: with its files or not, pointing its links here or not, over the tables already under this prefix or not. */
    public function withRestoreOptions(bool $restoreFiles, bool $rewriteUrls, bool $replaceExisting): self
    {
        $this->restoreFiles = $restoreFiles;
        $this->rewriteUrls = $rewriteUrls;
        $this->replaceExisting = $replaceExisting;

        return $this;
    }

    /** The content choice that names this archive. */
    public static function archiveChoice(string $filename): string
    {
        return self::ARCHIVES_FOLDER . '/' . basename($filename);
    }

    /** Whether this archive is among the instance's backups. */
    public static function hasArchive(string $filename): bool
    {
        return is_file(YESWIKI_INSTANCE_DIR . '/' . self::archiveChoice($filename));
    }

    /**
     * The backup archives that can be restored here, most recent first.
     *
     * @return list<array{filename: string, choice: string, date: string, type: string, source: string, size: int}>
     */
    public static function availableArchives(): array
    {
        $folder = YESWIKI_INSTANCE_DIR . '/' . self::ARCHIVES_FOLDER;
        if (!is_dir($folder)) {
            return [];
        }

        $archives = [];
        foreach (scandir($folder) ?: [] as $filename) {
            $parts = ArchiveFilename::parse($filename);
            if ($parts === []) {
                continue;
            }
            [$hours, $minutes] = explode('-', $parts['time']);
            $archives[] = [
                'filename' => $filename,
                'choice' => self::archiveChoice($filename),
                'date' => "{$parts['date']} $hours:$minutes",
                'type' => $parts['type'],
                'source' => $parts['source'],
                'size' => (int)filesize("$folder/$filename"),
            ];
        }
        usort($archives, static fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));

        return $archives;
    }

    /**
     * The seven steps, in order, stopping at the first failure.
     *
     * @throws \Exception with a message naming what failed and why
     */
    public function install(): void
    {
        $this->connectDatabase();
        $archive = $this->archivePath();
        $restoresDatabase = $archive !== '' && ArchiveService::archiveType(basename($archive)) !== 'only_files';
        if (!($restoresDatabase && $this->replaceExisting)) {
            $this->checkTablePrefix();
        }
        if ($archive !== '') {
            if ($restoresDatabase) {
                $this->importArchiveDatabase($archive);
                $this->restoredDatabase = true;
            } else {
                $this->validateAdminAccount();
                $this->validateRootPage();
                $this->installDatabaseContent();
            }
            if ($this->restoreFiles && ArchiveService::archiveType(basename($archive)) !== 'only_db') {
                $this->importArchiveFiles($archive);
            }
        } elseif ($this->useBackup()) {
            $this->importBackup();
        } else {
            $this->validateAdminAccount();
            $this->validateRootPage();
            $this->installDatabaseContent();
        }
        $this->writeRobotsTxtFile();
        $this->writeSettings();
    }

    /** Creates the schema and the default content when this prefix holds no table yet, under a lock so one of several replicas does it; false when it was there. */
    public function createIfMissing(): bool
    {
        $this->connectDatabase();
        if ($this->ownTables() !== []) {
            return false;
        }

        return $this->underSchemaLock(function (): bool {
            if ($this->ownTables() !== []) {
                return false;
            }
            if ($this->adminName !== '') {
                $this->validateAdminAccount();
            }
            $this->validateRootPage();
            $this->installDatabaseContent();

            return true;
        });
    }

    /**
     * Every check that passed, in order, oldest first.
     *
     * @return list<array{result: string, output: string}>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * The configuration as the steps left it -- `db_database` for SQLite, `meta.robots`, the default layout and the version stamp are all decided during the install.
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    /** Where a wiki keeps its backup, absolute. */
    public static function backupFile(): string
    {
        return YESWIKI_INSTANCE_DIR . '/' . self::BACKUP_SQL_FILE;
    }

    /** Whether there is a backup here to install from. */
    public static function hasBackup(): bool
    {
        return file_exists(self::backupFile());
    }

    /**
     * The drivers this PHP can actually offer, as value => label.
     *
     * @return array<string, string>
     */
    public static function availableDrivers(): array
    {
        $drivers = [];
        if (extension_loaded('pdo_mysql')) {
            $drivers['mysql'] = 'MySQL / MariaDB';
        }
        if (extension_loaded('pdo_sqlite')) {
            $drivers['sqlite'] = 'SQLite';
        }
        if (extension_loaded('pdo_pgsql')) {
            $drivers['pgsql'] = 'PostgreSQL';
        }

        return $drivers;
    }

    /** The connection, once there is one. */
    private function db(): \PDO
    {
        if ($this->dbLink === null) {
            throw new \Exception('the installer used the database before connecting to it');
        }

        return $this->dbLink;
    }

    /** The archive this install restores, absolute, or '' when it restores none. */
    protected function archivePath(): string
    {
        if (!str_starts_with($this->contentSQL, self::ARCHIVES_FOLDER . '/') || !str_ends_with($this->contentSQL, '.zip')) {
            return '';
        }

        return self::hasArchive($this->contentSQL) ? YESWIKI_INSTANCE_DIR . '/' . self::archiveChoice($this->contentSQL) : '';
    }

    /** Whether the archive the install restores holds a database, so the admin account comes from it. */
    public static function archiveHoldsDatabase(string $contentSQL): bool
    {
        return str_ends_with($contentSQL, '.zip') && ArchiveService::archiveType(basename($contentSQL)) !== 'only_files';
    }

    protected function useBackup(): bool
    {
        return $this->contentSQL === self::BACKUP_SQL_FILE && file_exists(self::backupFile());
    }

    protected function dbDriver(): string
    {
        return $this->config['db_driver'] ?? 'mysql';
    }

    /** Connect to the database server, creating the database if needed (SQLite files are simply created in place; for MySQL/PostgreSQL a CREATE DATABASE is attempted when the database is missing). */
    protected function connectDatabase(): void
    {
        $driver = $this->dbDriver();
        $pdoOptions = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];

        if ($driver === 'sqlite') {
            $this->config['db_database'] = self::SQLITE_DATABASE_PATH;
            $databaseFile = YESWIKI_INSTANCE_DIR . '/' . self::SQLITE_DATABASE_PATH;
            if (!is_dir(dirname($databaseFile))) {
                @mkdir(dirname($databaseFile), 0755, true);
            }
            try {
                $this->dbLink = new \PDO('sqlite:' . $databaseFile, null, null, $pdoOptions);
            } catch (\PDOException $th) {
                throw new \Exception(_t('TEST_DATABASE_CONNECTION') . ' :<br />' . _t('ERROR') . ' "' . $th->getMessage() . '"');
            }
            $this->pass(_t('TEST_DATABASE_CONNECTION'));
            $this->db()->exec('PRAGMA foreign_keys = ON');
            $this->db()->exec('PRAGMA journal_mode = WAL');
            $this->db()->exec('PRAGMA busy_timeout = 5000');

            return;
        }

        try {
            $this->dbLink = new \PDO(
                $this->serverDsn($driver),
                $this->config['db_user'],
                $this->config['db_password'],
                $pdoOptions
            );
        } catch (\PDOException $th) {
            throw new \Exception(_t('TEST_DATABASE_CONNECTION') . ' :<br />' . _t('INCORRECT_DB_HOST_PASSWORD_OR_USER') . '<br />' . _t('ERROR') . ' "' . $th->getMessage() . '"');
        }
        $this->pass(_t('TEST_DATABASE_CONNECTION'));

        if ($this->databaseExists($driver)) {
            $this->pass(_t('SEARCH_FOR_DATABASE') . ' "' . $this->config['db_database'] . '"');
        } else {
            $this->pass(
                _t('SEARCH_FOR_DATABASE') . ' "' . $this->config['db_database'] . '" :<br />'
                    . _t('NO_DATABASE_FOUND_TRY_TO_CREATE'),
                'warning'
            );
            try {
                $quotedName = $driver === 'pgsql'
                    ? $this->config['db_database']
                    : '`' . $this->config['db_database'] . '`';
                $this->db()->exec('CREATE DATABASE ' . $quotedName);
            } catch (\PDOException $th) {
                throw new \Exception(_t('TRYING_TO_CREATE_DATABASE') . ' "' . $this->config['db_database'] . '" :<br />' . _t('DATABASE_COULD_NOT_BE_CREATED_YOU_MUST_CREATE_IT_MANUALLY'));
            }
            $this->pass(_t('TRYING_TO_CREATE_DATABASE') . ' "' . $this->config['db_database'] . '"');
        }

        try {
            $this->dbLink = new \PDO(
                $this->serverDsn($driver) . ';dbname=' . $this->config['db_database'],
                $this->config['db_user'],
                $this->config['db_password'],
                $pdoOptions
            );
        } catch (\PDOException $th) {
            throw new \Exception(_t('SEARCH_FOR_DATABASE') . ' "' . $this->config['db_database'] . '" :<br />' . _t('DATABASE_DOESNT_EXIST_YOU_MUST_CREATE_IT'));
        }

        if ($driver === 'mysql') {
            $this->db()->exec('SET NAMES utf8mb4 COLLATE utf8mb4_general_ci');
        } else {
            $this->db()->exec("SET client_encoding TO 'UTF8'");
        }
    }

    /** A connection to the *server*, before the wiki's own database is known to exist. */
    private function serverDsn(string $driver): string
    {
        $dsn = $driver . ':host=' . $this->config['db_host'];
        if (!empty($this->config['db_port'])) {
            $dsn .= ';port=' . $this->config['db_port'];
        }
        if ($driver === 'pgsql') {
            $dsn .= ';dbname=postgres';
        }

        return $dsn;
    }

    private function databaseExists(string $driver): bool
    {
        try {
            if ($driver === 'pgsql') {
                $stmt = $this->db()->query(
                    'SELECT 1 FROM pg_database WHERE datname = ' . $this->db()->quote($this->config['db_database'])
                );

                return $stmt !== false && $stmt->fetchColumn() !== false;
            }
            $this->db()->exec('USE `' . $this->config['db_database'] . '`');

            return true;
        } catch (\PDOException $th) {
            return false;
        }
    }

    /** Refuses a prefix whose tables already exist, telling another wiki's longer prefix apart from this one's own tables. */
    protected function checkTablePrefix(): void
    {
        if ($this->ownTables() !== []) {
            throw new \Exception(_t('CHECK_EXISTING_TABLE_PREFIX') . ' ("' . $this->config['table_prefix'] . '") :<br />' . _t('TABLE_PREFIX_ALREADY_USED'));
        }
        $this->pass(_t('CHECK_EXISTING_TABLE_PREFIX'));
    }

    /** @return list<string> the tables under this wiki's prefix */
    private function ownTables(): array
    {
        $driver = $this->dbDriver();
        if ($driver === 'sqlite') {
            $query = "SELECT name FROM sqlite_master WHERE type='table'";
        } elseif ($driver === 'pgsql') {
            $query = "SELECT tablename FROM pg_tables WHERE schemaname = 'public'";
        } else {
            $query = 'SHOW TABLES';
        }

        try {
            $stmt = $this->db()->query($query);
            $tables = ($stmt === false) ? [] : array_values(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
        } catch (\PDOException $th) {
            $tables = [];
        }

        return DumpRewriter::ownTables($tables, (string)$this->config['table_prefix']);
    }

    /** @param \Closure(): bool $work run while holding the database's lock on this prefix's schema */
    private function underSchemaLock(\Closure $work): bool
    {
        $name = 'yeswiki-schema-' . substr(sha1((string)$this->config['table_prefix']), 0, 16);
        $driver = $this->dbDriver();
        $handle = null;
        if ($driver === 'mysql') {
            $this->db()->query('SELECT GET_LOCK(' . $this->db()->quote($name) . ', 120)');
        } elseif ($driver === 'pgsql') {
            $this->db()->query('SELECT pg_advisory_lock(hashtext(' . $this->db()->quote($name) . '))');
        } else {
            $handle = fopen(YESWIKI_INSTANCE_DIR . '/private/' . $name . '.lock', 'c');
            if ($handle !== false) {
                flock($handle, LOCK_EX);
            }
        }
        try {
            return $work();
        } finally {
            if ($driver === 'mysql') {
                $this->db()->query('SELECT RELEASE_LOCK(' . $this->db()->quote($name) . ')');
            } elseif ($driver === 'pgsql') {
                $this->db()->query('SELECT pg_advisory_unlock(hashtext(' . $this->db()->quote($name) . '))');
            } elseif (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    protected function validateAdminAccount(): void
    {
        if (strlen($this->adminPassword) < 5) {
            throw new \Exception(_t('CHECKING_THE_ADMIN_PASSWORD') . ' :<br />' . _t('PASSWORD_TOO_SHORT'));
        }
        $this->pass(_t('CHECKING_THE_ADMIN_PASSWORD'));

        if ($this->adminPassword !== $this->adminPasswordConf) {
            throw new \Exception(_t('CHECKING_THE_ADMIN_PASSWORD_CONFIRMATION') . ' :<br />' . _t('ADMIN_PASSWORD_ARE_DIFFERENT'));
        }
        $this->pass(_t('CHECKING_THE_ADMIN_PASSWORD_CONFIRMATION'));

        if (
            empty($this->adminName)
            || strlen($this->adminName) > 80
            || !preg_match('/^[^!#@<>\\\\\/][^<>\\\\\/]{2,}$/', $this->adminName)
        ) {
            throw new \Exception(_t('CHECKING_THE_ADMIN_NAME') . ' :<br />' . _t('USER_THIS_IS_NOT_A_VALID_NAME'));
        }
        $this->pass(_t('CHECKING_THE_ADMIN_NAME'));
    }

    protected function validateRootPage(): void
    {
        $this->config['root_page'] = trim($this->config['root_page']);
        if (!preg_match('/^' . WN_CAMEL_CASE_EVOLVED . '$/', $this->config['root_page'])) {
            throw new \Exception(_t('CHECKING_ROOT_PAGE_NAME') . ' :<br />' . _t('INCORRECT_ROOT_PAGE_NAME'));
        }
        $this->pass(_t('CHECKING_ROOT_PAGE_NAME'));
    }

    /** Hashes the admin password with the same 'auto' algorithm the runtime PasswordHasherFactory (src/Identity/Service/PasswordHasherFactory.php) configures for User::class, so the seeded hash is exactly what UserManager would produce. */
    protected function hashAdminPassword(): string
    {
        $factory = new PasswordHasherFactory(['admin' => ['algorithm' => 'auto']]);

        return $factory->getPasswordHasher('admin')->hash($this->adminPassword);
    }

    /** Create the tables and insert the default pages from the .sql.twig templates. */
    protected function installDatabaseContent(): void
    {
        $replacements = [
            'prefix' => $this->config['table_prefix'],
            'siteTitle' => $this->config['yeswiki_name'],
            'WikiName' => $this->adminName,
            'email' => $this->adminEmail,
            'rootPage' => $this->config['root_page'],
            'url' => $this->config['base_url'],

            'adminUserBody' => json_encode([
                'email' => $this->adminEmail,
                'motto' => '',
                'revisioncount' => '20',
                'changescount' => '50',
                'doubleclickedit' => 'Y',
                'signuptime' => date('Y-m-d H:i:s'),
                'show_comments' => 'N',
                'password' => $this->hashAdminPassword(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),

            'adminUserMetadata' => json_encode(['acls' => ['write' => "%\n@admins"]]),
        ];

        if (!$this->execSqlTemplate('installation-create-tables.sql.twig', $replacements)) {
            $this->dropEmptyTables();
            throw new \Exception(_t('CREATION_OF_TABLES') . ' :<br />' . _t('NOT_POSSIBLE_TO_CREATE_SQL_TABLES') . $this->sqlErrorDetail());
        }
        $this->pass(_t('CREATION_OF_TABLES'));

        $this->db()->beginTransaction();
        if (!$this->execSqlTemplate('installation-default-content.sql.twig', $replacements)) {
            $this->db()->rollBack();
            $this->dropEmptyTables();
            throw new \Exception(_t('INSERTION_OF_PAGES') . ' :<br />' . _t('ALREADY_CREATED') . ' ?' . $this->sqlErrorDetail());
        }
        $this->db()->commit();
        $this->pass(_t('INSERTION_OF_PAGES'));

        $this->installJournal();
        $this->installQueue();
        $this->installSearchIndex();
    }

    /** Create the Journal, so a fresh wiki records its first act rather than its first migration (ticket 51 / ADR-0025). */
    private function installJournal(): void
    {
        $db = $this->dbLink;
        if ($db === null) {
            throw new \Exception('no database connection');
        }

        SchemaCreator::createJournal($db, $this->config['table_prefix']);

        $this->pass(_t('CREATION_OF_JOURNAL'));
    }

    /** Create the tables of the background queue, so the first request of a fresh wiki can already dispatch, and the one sessions live in. */
    private function installQueue(): void
    {
        $db = $this->dbLink;
        if ($db === null) {
            throw new \Exception('no database connection');
        }

        SchemaCreator::createQueue($db, $this->config['table_prefix']);
        SchemaCreator::createSessions($db, $this->config['table_prefix']);

        $this->pass(_t('CREATION_OF_QUEUE'));
    }

    /** Create the search index and send a ReindexContent per seeded Content (ticket 18 / ADR-0015), after the queue exists. */
    private function installSearchIndex(): void
    {
        $db = $this->dbLink;
        if ($db === null) {
            throw new \Exception('no database connection');
        }

        SchemaCreator::createSearchIndex($db, $this->config['table_prefix']);

        $wiki = new DbService(new ParameterBag($this->config + ['debug' => false]));
        $transport = new QueueTransport($wiki, new QueueSchema($wiki), new NativeClock());
        foreach ($wiki->loadAll("SELECT DISTINCT tag FROM {$wiki->prefixTable('pages')} WHERE latest = 'Y'") as $row) {
            $transport->send(new Envelope(new ReindexContent((string)$row['tag'])));
        }

        $this->pass(_t('CREATION_OF_SEARCH_INDEX'));
    }

    /** Restore the database from private/backups/content.sql, adapting the table prefix. */
    protected function importBackup(): void
    {
        $sql = file_get_contents(self::backupFile());
        if ($sql === false) {
            throw new \Exception(_t('IMPORT_DB_BACKUP') . ' :<br />' . _t('NOT_POSSIBLE_TO_IMPORT_BACKUP_SQL'));
        }

        preg_match('/`(.*)pages`/m', $sql, $matches);
        $backupPrefix = $matches[1] ?? null;
        if ($backupPrefix === null) {
            throw new \Exception(_t('IMPORT_DB_BACKUP') . ' :<br />' . _t('NO_PREFIX_FOUND_IN_BACKUP_SQL'));
        }
        if ($backupPrefix !== $this->config['table_prefix']) {
            $sql = str_replace($backupPrefix, $this->config['table_prefix'], $sql);
        }

        try {
            $statement = '';
            foreach (explode("\n", $sql) as $line) {
                if (substr($line, 0, 2) === '--' || trim($line) === '') {
                    continue;
                }
                $statement .= $line;
                if (substr(trim($line), -1) === ';') {
                    $this->db()->exec($statement);
                    $statement = '';
                }
            }
        } catch (\PDOException $th) {
            throw new \Exception(_t('IMPORT_DB_BACKUP') . ' :<br />' . _t('NOT_POSSIBLE_TO_IMPORT_BACKUP_SQL') . '<br />' . _t('ERROR') . ' "' . $th->getMessage() . '"');
        }
        $this->pass(_t('IMPORT_DB_BACKUP'));
    }

    /**
     * Replay an archive's dump under this install's prefix, staged beside any tables already there and swapped in once complete.
     *
     * @throws \Exception naming what failed
     */
    protected function importArchiveDatabase(string $archive): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new \Exception(_t('INSTALL_RESTORE_FROM_ARCHIVE') . ' :<br />' . _t('INSTALL_RESTORE_ZIP_CANNOT_OPEN'));
        }

        try {
            $sqlName = ArchiveService::PRIVATE_FOLDER_NAME_IN_ZIP . '/' . ArchiveService::SQL_FILENAME_IN_PRIVATE_FOLDER_IN_ZIP;
            if ($zip->locateName($sqlName) === false) {
                throw new \Exception(_t('INSTALL_RESTORE_FROM_ARCHIVE') . ' :<br />' . _t('INSTALL_RESTORE_SQL_NOT_FOUND'));
            }
            $open = static function () use ($zip, $sqlName) {
                $stream = $zip->getStream($sqlName);
                if ($stream === false) {
                    throw new \Exception(_t('INSTALL_RESTORE_SQL_NOT_FOUND'));
                }

                return $stream;
            };

            $rewrite = null;
            if ($this->rewriteUrls) {
                $info = json_decode((string)$zip->getFromName(ArchiveService::PRIVATE_FOLDER_NAME_IN_ZIP . '/' . ArchiveService::INFO_FILENAME_IN_PRIVATE_FOLDER_IN_ZIP), true);
                $substitutions = DumpRewriter::substitutions(is_array($info) ? (string)($info['base_url'] ?? '') : '', (string)$this->config['base_url']);
                if ($substitutions !== []) {
                    $rewrite = static fn (string $statement): string => DumpRewriter::rewriteUrls($statement, $substitutions);
                    $this->pass(_t('INSTALL_RESTORE_REWRITE_URLS') . ' ' . htmlspecialchars((string)array_key_first($substitutions)) . ' &rarr; ' . htmlspecialchars((string)reset($substitutions)));
                }
            }

            try {
                (new DbService(new ParameterBag($this->config + ['debug' => false])))->restoreStagedFromStream($open, $rewrite);
            } catch (\Throwable $th) {
                throw new \Exception(_t('INSTALL_RESTORE_FROM_ARCHIVE') . ' :<br />' . htmlspecialchars($th->getMessage()));
            }
        } finally {
            $zip->close();
        }
        $this->pass(_t('INSTALL_RESTORE_FROM_ARCHIVE') . ' <tt>' . htmlspecialchars(basename($archive)) . '</tt>');
    }

    /**
     * Extract an archive's files into the instance and take its settings, except those that say where this install is.
     *
     * @throws \Exception naming what failed
     */
    protected function importArchiveFiles(string $archive): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new \Exception(_t('INSTALL_RESTORE_FILES') . ' :<br />' . _t('INSTALL_RESTORE_ZIP_CANNOT_OPEN'));
        }

        $failed = [];
        try {
            $stated = $zip->getFromName(basename($this->configFile));
            try {
                $archived = $stated === false ? [] : ArchiveService::archivedSettings($stated);
            } catch (\Exception $refused) {
                throw new \Exception(_t('INSTALL_RESTORE_FILES') . ' :<br />' . htmlspecialchars($refused->getMessage()), 0, $refused);
            }
            $skipPrefix = ArchiveService::PRIVATE_FOLDER_NAME_IN_ZIP . '/';
            $database = [self::SQLITE_DATABASE_PATH, self::SQLITE_DATABASE_PATH . '-wal', self::SQLITE_DATABASE_PATH . '-shm'];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if ($name === '' || str_starts_with($name, $skipPrefix) || ArchiveService::isLocalOnly($name) || ArchiveService::isRuntime($name) || in_array($name, $database, true) || str_contains($name, '..')) {
                    continue;
                }
                if (str_ends_with($name, '/')) {
                    $directory = YESWIKI_INSTANCE_DIR . '/' . $name;
                    if (!is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
                        $failed[] = $name;
                    }
                    continue;
                }
                if (!$zip->extractTo(YESWIKI_INSTANCE_DIR, $name)) {
                    $failed[] = $name;
                }
            }

            $this->config = ArchiveService::mergedSettings($this->config, $archived);
        } finally {
            $zip->close();
        }

        if ($failed !== []) {
            throw new \Exception(_t('INSTALL_RESTORE_FILES') . ' :<br />' . htmlspecialchars(implode(', ', array_slice($failed, 0, 5))));
        }
        $this->pass(_t('INSTALL_RESTORE_FILES'));
    }

    /** After a failed content insertion, drop the tables left empty so the installation can be retried from a clean state. */
    private function dropEmptyTables(): void
    {
        $driver = $this->dbDriver();
        foreach (self::TABLE_NAMES as $tableName) {
            $fullTableName = $this->config['table_prefix'] . $tableName;
            $quotedName = $driver === 'mysql' ? "`$fullTableName`" : "\"$fullTableName\"";
            try {
                $countStmt = $this->db()->query("SELECT COUNT(*) FROM $quotedName");
                if ($countStmt !== false && (int)$countStmt->fetchColumn() === 0) {
                    $this->db()->exec("DROP TABLE IF EXISTS $quotedName");
                }
            } catch (\Throwable $th) {
            }
        }
    }

    protected function writeRobotsTxtFile(): void
    {
        $allowRobots = isset($this->config['allow_robots']) && $this->config['allow_robots'] == '1';
        $rule = $allowRobots ? 'Allow' : 'Disallow';

        $robotsFile = YESWIKI_INSTANCE_DIR . '/robots.txt';
        $existing = file_exists($robotsFile) ? file_get_contents($robotsFile) : false;
        if ($existing !== false) {
            $robotFile = $existing;
            $agentPattern = "/User-agent: \*(\r?\n?)(?:\s*(?:Disa|A)llow:\s*\/\s*)?/";
            if (preg_match($agentPattern, $robotFile)) {
                $robotFile = preg_replace($agentPattern, 'User-agent: *$1' . $rule . ': /$1', $robotFile) ?? $robotFile;
            } else {
                $robotFile .= "\nUser-agent: *\n$rule: /\n";
            }
        } else {
            $robotFile = "User-agent: *\n$rule: /\n";
        }

        if (!$allowRobots) {
            $this->config['meta'] = array_merge(
                $this->config['meta'] ?? [],
                ['robots' => 'noindex,nofollow,max-image-preview:none,noarchive,noimageindex']
            );
        }

        unset($this->config['allow_robots']);

        if (file_put_contents($robotsFile, $robotFile) === false) {
            throw new \Exception(_t('WRITE_ROBOT_TXT') . ' :<br />' . _t('ROBOT_TXT_NOT_WRITABLE'));
        }
        $this->pass(_t('WRITE_ROBOT_TXT'));
    }

    /**
     * Write an instance's private/.env, which holds what the configuration file must never hold.
     *
     * @param array<string, string> $values variable name => value
     *
     * @throws \Exception when the file cannot be written
     */
    public static function writeEnvironmentFile(array $values): string
    {
        $directory = YESWIKI_INSTANCE_DIR . '/private';
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new \Exception("Could not create $directory.");
        }

        $lines = [];
        foreach ($values as $name => $value) {
            $lines[] = $name . '="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
        }

        $file = $directory . '/.env';
        $kept = is_file($file) ? rtrim((string)file_get_contents($file)) . "\n" : '';

        if (file_put_contents($file, $kept . implode("\n", $lines) . "\n") === false) {
            throw new \Exception("Could not write $file.");
        }
        chmod($file, 0o600);

        return $file;
    }

    /** Adapts the base url ending to the rewrite mode. */
    public static function baseUrlForRewriteMode(string $baseUrl, bool $rewriteMode): string
    {
        if ($rewriteMode && str_ends_with($baseUrl, '/?')) {
            return substr($baseUrl, 0, -1);
        }
        if (!$rewriteMode && str_ends_with($baseUrl, '/')) {
            return $baseUrl . '?';
        }

        return $baseUrl;
    }

    /** The host's settings an install writes to private/.env, the ones a wiki cannot start without. */
    public const HOST_SETTINGS = ['db_driver', 'db_host', 'db_port', 'db_database', 'db_user', 'db_password', 'table_prefix', 'base_url', 'rewrite_mode'];

    /** Stores what the wiki decides in its database, then the host's settings in private/.env, last, since database settings are what makes a wiki installed (replicas 20). */
    protected function writeSettings(): void
    {
        foreach (['allow_raw_html', 'rewrite_mode'] as $name) {
            if (isset($this->config[$name])) {
                $this->config[$name] = in_array($this->config[$name], ['1', true, 'true'], true);
            }
        }
        if (isset($this->config['base_url'], $this->config['rewrite_mode']) && is_string($this->config['base_url'])) {
            $this->config['base_url'] = self::baseUrlForRewriteMode(trim($this->config['base_url']), (bool)$this->config['rewrite_mode']);
        }
        unset($this->config['yeswiki_version'], $this->config['yeswiki_release']);

        if (!$this->restoredDatabase && !$this->useBackup()) {
            $this->config += $this->defaultLayout();
            $this->storeTheWikisSettings();
            $this->pass(_t('WRITE_CONFIG'));
        }

        $host = $this->hostSettings();
        if ($host === []) {
            return;
        }
        $envFile = new EnvFile();
        if (!$envFile->store($host)) {
            throw new EnvFileNotWritten($envFile->path(), $envFile->contentsFor($host));
        }
        $this->pass(_t('WRITE_CONFIG') . ' <tt>' . $envFile->path() . '</tt>');
    }

    /** @return array<string, mixed> the host's settings this install decided, less those the process environment already states */
    public function hostSettings(): array
    {
        $fromTheFile = array_filter(explode(',', (string)getenv('SYMFONY_DOTENV_VARS')));
        $skipped = $this->dbDriver() === 'sqlite' ? ['db_host', 'db_port', 'db_database', 'db_user', 'db_password'] : [];
        $host = [];
        foreach (self::HOST_SETTINGS as $key) {
            if (in_array($key, $skipped, true) || !array_key_exists($key, $this->config)) {
                continue;
            }
            $name = strtoupper($key);
            if (getenv($name) !== false && !in_array($name, $fromTheFile, true)) {
                continue;
            }
            if ($key === 'db_port' && ($this->config[$key] === '' || $this->config[$key] === null)) {
                continue;
            }
            $host[$key] = $this->config[$key];
        }

        return $host;
    }

    /** The wiki's own settings go to its database, less the defaults, the host's and what the environment forces (replicas 04 and 20). */
    private function storeTheWikisSettings(): void
    {
        $forced = self::environmentForcedValues();
        $defaults = YesWikiInit::defaults();
        $settings = array_filter(
            $this->config,
            static fn (mixed $value, string $key): bool => !SettingKinds::isOperator($key)
                && !array_key_exists($key, $forced)
                && (in_array($key, ['root_page', 'yeswiki_name', 'default_language'], true) || !array_key_exists($key, $defaults) || $defaults[$key] !== $value),
            ARRAY_FILTER_USE_BOTH
        );
        (new WikiSettings(new DbService(new ParameterBag($this->config + ['debug' => false]))))->store($settings);
    }

    /**
     * The chrome a fresh wiki wears, as configuration (ticket 30).
     *
     * @return array<string, mixed>
     */
    private function defaultLayout(): array
    {
        return [
            LayoutService::TITLE => '',
            LayoutService::LOGO => '',
            LayoutService::BRAND => 'text',
            LayoutService::ACCOUNT_BUTTON => true,
            LayoutService::NAVBAR => 'MenuNavigation',
            LayoutService::QUICK_MENU => 'MenuAccesRapide',
        ] + LayoutService::FLAG_DEFAULTS;
    }

    /**
     * Render a Twig SQL template file.
     *
     * @param string               $templateFile absolute path to the .sql.twig template file
     * @param array<string, mixed> $variables    variables to pass to the template
     */
    public static function renderSqlTemplate(string $templateFile, array $variables = []): string
    {
        $loader = new \Twig\Loader\FilesystemLoader(dirname($templateFile));
        $twig = new \Twig\Environment($loader, [
            'autoescape' => false,
        ]);
        $twig->setLexer(new \Twig\Lexer($twig, [
            'tag_comment' => ['<#', '#>'],
            'tag_block' => ['<%', '%>'],
            'tag_variable' => ['[[', ']]'],
            'interpolation' => ['#{', '}'],
        ]));

        return $twig->render(basename($templateFile), $variables);
    }

    /**
     * Split a SQL script into individual statements, respecting single-quoted string literals (including '' escaped quotes) so that semicolons inside string values are not mistaken for statement separators.
     *
     * @return string[]
     */
    public static function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $inString = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $current .= $char;
            if ($char === "'") {
                if ($inString && ($sql[$i + 1] ?? '') === "'") {
                    $current .= "'";
                    $i++;
                    continue;
                }
                $inString = !$inString;
                continue;
            }
            if ($char === ';' && !$inString) {
                $statements[] = $current;
                $current = '';
            }
        }
        if (trim($current) !== '') {
            $statements[] = $current;
        }

        return array_values(array_filter(array_map('trim', $statements), function ($statement) {
            return self::stripSqlComments($statement) !== '';
        }));
    }

    /** A statement with its `--` line comments removed, for deciding whether it does anything. */
    private static function stripSqlComments(string $statement): string
    {
        $withoutComments = preg_replace('/^\s*--[^\n]*$/m', '', $statement) ?? $statement;

        return trim(str_replace(';', '', $withoutComments));
    }

    /** Render a .sql.twig template for the current driver, substitute the {{keyword}} placeholders and execute the resulting statements. */
    /** @param array<string, mixed> $replacements */
    private function execSqlTemplate(string $templateName, array $replacements): bool
    {
        $sql = self::renderSqlTemplate(
            YESWIKI_PROGRAM_DIR . '/templates/' . $templateName,
            [
                'driver' => $this->dbDriver(),
                'admin' => $this->adminName !== '',

                'bodyType' => SqlDialectFactory::forDriver($this->dbDriver())->jsonColumnType(),
            ]
        );

        $db = $this->dbLink;
        if ($db === null) {
            return false;
        }

        $previousSqlMode = null;
        if ($this->dbDriver() === 'mysql') {
            $modeStatement = $db->query('SELECT @@SESSION.sql_mode');
            $previousSqlMode = $modeStatement === false ? '' : (string)$modeStatement->fetchColumn();
            $db->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')");
        }

        try {
            foreach ($replacements as $keyword => $value) {
                $quoted = $db->quote((string)$value);
                $sql = str_replace('{{' . $keyword . '}}', substr($quoted, 1, -1), $sql);
            }

            foreach (self::splitSqlStatements($sql) as $statement) {
                $db->exec($statement);
            }
        } catch (\PDOException $th) {
            $this->lastSqlError = $th->getMessage();

            return false;
        } finally {
            if ($previousSqlMode !== null) {
                $db->exec('SET SESSION sql_mode = ' . $db->quote($previousSqlMode));
            }
        }

        return true;
    }

    /** The driver's message for the last failed statement, ready to append to an error. */
    private function sqlErrorDetail(): string
    {
        return $this->lastSqlError === null
            ? ''
            : '<br /><code>' . htmlspecialchars($this->lastSqlError, ENT_QUOTES) . '</code>';
    }

    /** Configuration values forced by the environment, as configKey => value: every private/.env entry plus the known variables from the real environment. */
    /** @return array<string, mixed> */
    public static function environmentForcedValues(): array
    {
        $values = [];
        foreach (YesWikiLoader::envFileValues() as $name => $value) {
            if (!in_array($name, EnvironmentConfiguration::NOT_CONFIG, true)) {
                $values[EnvironmentConfiguration::ENV_ALIASES[$name] ?? strtolower($name)] = $value;
            }
        }
        foreach (EnvironmentConfiguration::knownEnvNames() as $name => $key) {
            $value = getenv($name);
            if ($value !== false) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function mapLegacyKeys(array $config): array
    {
        foreach (self::LEGACY_KEY_MAPPING as $oldKey => $newKey) {
            if (isset($config[$oldKey]) && !isset($config[$newKey])) {
                $config[$newKey] = $config[$oldKey];
            }
            unset($config[$oldKey]);
        }

        return $config;
    }

    private function pass(string $output, string $result = 'success'): void
    {
        $this->messages[] = ['result' => $result, 'output' => $output];
    }
}
