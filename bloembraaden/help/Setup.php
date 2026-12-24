<?php
declare(strict_types=1);

namespace Bloembraaden;

use PDO, PDOException, Exception, stdClass;

if (class_exists('Setup')) {
    return new Setup();
}

class Setup
{
    public static bool $INSTALL, $VERBOSE, $NOT_IN_STOCK_CAN_BE_ORDERED, $NEWRELIC_RECORDS_BACKEND = false;
    public static int $instance_id, $DECIMAL_DIGITS, $SEARCH_CACHE_REFRESH_MINUTES, $SEARCH_CACHE_MAX_MINUTES, $FILTERED_CACHE_MAX_MINUTES, $REMEMBER_HISTORY_DAYS, $KEEP_LOGS_DAYS;
    public static int $client_id = 0; // the client the current instance belongs to
    public static string $DECIMAL_SEPARATOR, $RADIX, $timezone, $THEDATE;
    public static string $VERSION, $UPLOADS, $INVOICE, $LOGFILE, $DBCACHE, $CDNROOT, $CDNPATH, $HASHKEY, $LOGFILE_STARTSWITH;
    public static string $PRESENTATION_INSTANCE, $INSTANCE_DOMAIN, $HOMEPAGE_SLUG, $MAX_MEMORY_LIMIT, $FRAME_ANCESTORS;
    public static float $BACKGROUND_PAUSE_RATIO;
    public static array $translations;
    public static stdClass $MAIL;
    private static int $ms_delta, $ms_delta_measured;
    private static ?PDO $DB_MAIN_CONN = null;
    private static stdClass $DB_MAIN;
    public const AVAILABLE_TIMEZONES = array(
        'Europe/London',
        'Europe/Amsterdam',
        'Europe/Brussels',
        'Europe/Paris',
        'Europe/Berlin',
    );
    private const DB_INIT_TRIES = 5;
    private const MS_DELTA_REFRESH_SECONDS = 86400;

    public function __construct()
    {
        self::loadConfig();
        // setup some cleaning for when execution ends
        register_shutdown_function(
            function () {
                // leave the connection in a good state when the script ends to be reused by postgres
                self::abandonDatabaseConnection(self::$DB_MAIN_CONN);
                // also log any serious errors
                self::logErrors();
            });
    }

    public static function logErrors(): void
    {
        if (($e = error_get_last())) {
            $message = "{$e['message']} ({$e['file']}:{$e['line']})";
            Help::addError(new \Exception($message, $e['type']));
            if (Help::$LOGGER instanceof LoggerInterface) Help::$LOGGER->log(sprintf(__('An error occurred in %s.', 'peatcms'), $e['file']));
        }

        $error_messages = Help::logErrorMessages();
        // newrelic reporting
        if (extension_loaded('newrelic')) {
            if (isset($error_messages)) newrelic_notice_error($error_messages);
            newrelic_add_custom_parameter('bloembraaden_instance', self::$INSTANCE_DOMAIN ?? 'unknown');
            newrelic_add_custom_parameter('bloembraaden_output_json', Help::$OUTPUT_JSON);
        }
    }

    /**
     * The db server is the single source of truth for Bloembraaden regarding the timestamp
     * @return int the timestamp (in seconds) that you can compare to any date_ value coming from the db server
     */
    public static function getNow(): int
    {
        return (int)floor((1000 * microtime(true) - self::getMsDelta()) / 1000);
    }

    /**
     * Converts a php (ms) timestamp to the db server clock
     * @param int $timestamp_ms timestamp in milliseconds according to php
     * @return int the timestamp in milliseconds according to the db server
     */
    public static function getNowFrom(int $timestamp_ms = 0): int
    {
        return $timestamp_ms - self::getMsDelta();
    }

    /**
     * Offset in milliseconds of the php clock relative to the db server (php - db).
     * The php clock is read before and after the query, the midpoint cancels out the (symmetric) round trip.
     * The offset is cached application wide (DBCACHE is local to each app server) and refreshed daily,
     * reading the cache directly so a cache hit does not need a database connection.
     * @return int
     */
    private static function getMsDelta(): int
    {
        if (false === isset(self::$ms_delta) || time() - self::$ms_delta_measured > self::MS_DELTA_REFRESH_SECONDS) {
            @include self::$DBCACHE . 'ms_delta.serialized'; // sets $val when cached, same format as DB::appCacheSet()
            if (isset($val['delta'], $val['measured']) && time() - $val['measured'] <= self::MS_DELTA_REFRESH_SECONDS) {
                self::$ms_delta = $val['delta'];
                self::$ms_delta_measured = $val['measured'];
            } else {
                $before = microtime(true);
                $db_ms = (float)self::getMainDatabaseConnection()->query('SELECT 1000 * EXTRACT(EPOCH FROM clock_timestamp());')->fetchColumn(0);
                $after = microtime(true);
                self::$ms_delta = (int)round(500 * ($before + $after) - $db_ms);
                self::$ms_delta_measured = time();
                DB::get()->appCacheSet('ms_delta', array('delta' => self::$ms_delta, 'measured' => self::$ms_delta_measured));
            }
        }

        return self::$ms_delta;
    }

    public static function getMainDatabaseConnection(): PDO
    {
        return self::$DB_MAIN_CONN ?? (self::$DB_MAIN_CONN = self::initializeDatabaseConnection(self::$DB_MAIN));
    }

    private static function initializeDatabaseConnection(stdClass $db_properties, int $tries = 0): PDO
    {
        try {
            return new PDO(sprintf(
                'pgsql:sslmode=require;host=%s;port=%s;dbname=%s',
                $db_properties->host,
                $db_properties->port,
                $db_properties->name
            ), $db_properties->user, $db_properties->pass, array(
                PDO::ATTR_PERSISTENT => true,
                PDO::ATTR_EMULATE_PREPARES => true, // to use pool from pgbouncer which has no prepared statements
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => .5, // in seconds
            ));
        } catch (PDOException $e) {
            if (self::DB_INIT_TRIES > $tries) {
                sleep(1);
                return self::initializeDatabaseConnection($db_properties, ++$tries);
            } else {
                Help::$OUTPUT_JSON = file_get_contents('php://input') || 0 < count($_POST);
                Help::handleErrorAndStop($e, sprintf(__('No connection to database %s (tries: %d).', 'peatcms'), $db_properties->name, $tries));
            }
        }
    }

    private static function abandonDatabaseConnection(?PDO $connection): void
    {
        if (null !== $connection) {
            if (true === $connection->inTransaction()) {
                try {
                    $connection->rollBack();
                } catch (\Exception $e) {
                    Help::addError($e);
                    $connection = null;
                }
            }
            //$connection = null; <- use persistent connections, transaction time reduced by 30%
        }
    }

    private static function loadConfig(): void
    {
        // @since 0.32.0 always in UTC, the timezone changes when instance settings are loaded
        $current_date = gmdate('Y-m-d');
        $config = json_decode(file_get_contents(CORE . '../config.json'));
        self::$VERSION = $config->version;
        self::$UPLOADS = $config->uploads;
        self::$INVOICE = $config->invoice;
        self::$DBCACHE = $config->dbcache;
        self::$CDNROOT = $config->cdnroot;
        self::$CDNPATH = $config->cdnpath;
        self::$THEDATE = $current_date;
        self::$LOGFILE = "$config->logfile$current_date.log";
        self::$VERBOSE = $config->VERBOSE;
        self::$HASHKEY = $config->HASHKEY;
        self::$INSTALL = $config->install;
        self::$DB_MAIN = $config->DB_MAIN;
        self::$MAIL = $config->MAIL;
        self::$LOGFILE_STARTSWITH = $config->logfile;
        self::$NEWRELIC_RECORDS_BACKEND = $config->newrelic_records_backend ?? false;
        self::$MAX_MEMORY_LIMIT = Help::getMemorySize($config->max_memory_limit ?? '1g');
        self::$FRAME_ANCESTORS = $config->frame_ancestors ?? '\'none\'';
        // @since 0.32.0 cached search pages are refreshed when visited after this many minutes, and not served anymore after max minutes
        self::$SEARCH_CACHE_REFRESH_MINUTES = (int)($config->search_cache_refresh_minutes ?? 30);
        self::$SEARCH_CACHE_MAX_MINUTES = (int)($config->search_cache_max_minutes ?? 120);
        // @since 0.32.2 cached filtered pages that are not visited for this many minutes are removed
        self::$FILTERED_CACHE_MAX_MINUTES = (int)($config->filtered_cache_max_minutes ?? 1440);
        self::$REMEMBER_HISTORY_DAYS = (int)($config->remember_history_days ?? 400);
        self::$KEEP_LOGS_DAYS = (int)($config->keep_logs_days ?? 30);
        // @since 0.32.2 background work pauses this many times the time it worked, 1 keeps it at most at 50% of a core
        self::$BACKGROUND_PAUSE_RATIO = max(0.0, (float)($config->background_pause_ratio ?? 1));
        $config = null;
    }

    public static function loadInstanceSettingsFor(int $instance_id): void
    {
        if (self::$instance_id === $instance_id) return;
        self::loadInstanceSettings(new Instance(db()->fetchInstanceById($instance_id)));
    }

    public static function loadInstanceSettings(Instance $I): void
    {
        self::$instance_id = $I->getId(); // this is necessary for DB to output the correct pages and products etc.
        self::$client_id = $I->getClientId() ?? 0;
        self::$DECIMAL_SEPARATOR = (string)$I->getSetting('decimal_separator');
        self::$RADIX = (self::$DECIMAL_SEPARATOR === '.') ? ',' : '.';
        self::$DECIMAL_DIGITS = (int)$I->getSetting('decimal_digits');
        self::$NOT_IN_STOCK_CAN_BE_ORDERED = (bool)$I->getSetting('not_in_stock_can_be_ordered');
        self::$PRESENTATION_INSTANCE = $I->getPresentationInstance();
        self::$INSTANCE_DOMAIN = $I->getDomain();
        self::$HOMEPAGE_SLUG = $I->getSetting('homepage_slug') ?? '';
        // set timezone for the session
        // PAY ATTENTION the strings must be a valid timezone in PHP as well as in Postgresql
        self::$timezone = $I->getSetting('timezone') ?? 'Europe/Amsterdam';
        if (!in_array(self::$timezone, self::AVAILABLE_TIMEZONES)) {
            Help::addError(new Exception(sprintf('Not a timezone `%s`', self::$timezone)));
            Help::addMessage('Config error, unrecognized timezone', 'warn');
            self::$timezone = 'Europe/Amsterdam'; // this is a correct timezone and for now the default
        }
        if (false === self::getMainDatabaseConnection()->exec(sprintf('SET timezone TO \'%s\';', self::$timezone))) {
            Help::addError(new Exception('Failed to set timezone'));
        } else {
            date_default_timezone_set(self::$timezone);
        }
        // load translations
        self::loadTranslations(new \MoParser());
        $I = null;
    }

    public static function loadTranslations(\MoParser $mo_parser): void
    {
        self::$translations = $mo_parser->loadTranslationData(self::$PRESENTATION_INSTANCE, 'XX')['XX'];
    }
}

return new Setup();