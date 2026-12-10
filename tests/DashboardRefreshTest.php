<?php
/**
 * @author    MEG Venture <info@megventure.com>
 * @copyright 2019-2026 MEG Venture & Consulting Ltd.
 * @license   https://opensource.org/licenses/MIT MIT License
 *
 * Guards the 2.5.1 Dashboard notice refresh.
 *
 * Runs without PrestaShop: `php tests/DashboardRefreshTest.php`.
 *
 * What it is here to catch: up to 2.5.0 the Dashboard notice only read the cached
 * conversations, and the cache only moved with the cron URL or a visit to the module. Two
 * buyers answered on the marketplace at 22:06 were still "waiting for you" on the Dashboard
 * twenty minutes later, because the hourly cron had last run at 22:00. The notice must ask
 * for a background refresh whenever its copy is older than a few minutes, and that refresh
 * must settle a conversation the seller answered elsewhere.
 */
if (PHP_SAPI === 'cli' && !defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '8.1.0'); // standalone run outside PrestaShop
}
if (!defined('_PS_VERSION_')) {
    exit;
}

class Configuration
{
    public static $store = array();

    public static function get($k)
    {
        return array_key_exists($k, self::$store) ? self::$store[$k] : false;
    }

    public static function updateValue($k, $v)
    {
        self::$store[$k] = (string) $v;

        return true;
    }
}

class Shop
{
    public static function isFeatureActive()
    {
        return false;
    }
}

class Tools
{
    public static function substr($s, $start, $length = null)
    {
        return $length === null ? substr($s, $start) : substr($s, $start, $length);
    }

    public static function strtolower($s)
    {
        return strtolower($s);
    }
}

/** An in-memory stand-in for the two tables, understanding only the statements used here. */
class Db
{
    /** @var array id_thread => array{fingerprint, is_read, is_pinned} */
    public static $state = array();
    public static $cache = array();
    private static $instance;

    public static function getInstance()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function executeS($sql)
    {
        $rows = array();

        foreach (self::$state as $id => $row) {
            $rows[] = array('id_thread' => $id) + $row;
        }

        return $rows;
    }

    public function getRow($sql)
    {
        if (preg_match('/`cache_key` = "([^"]+)"/', $sql, $m)) {
            return isset(self::$cache[$m[1]]) ? self::$cache[$m[1]] : false;
        }

        $unread = 0;

        foreach (self::$state as $row) {
            $unread += $row['is_read'] ? 0 : 1;
        }

        return array('total' => count(self::$state), 'unread' => $unread, 'pinned' => 0);
    }

    public function execute($sql)
    {
        if (strpos($sql, 'prestashopapi_cache') !== false) {
            if (preg_match('/VALUES \("([^"]+)",\s*"(.*)",\s*"([^"]*)",\s*"([^"]*)"\)\s*$/s', $sql, $m)) {
                self::$cache[$m[1]] = array('payload' => stripslashes($m[2]), 'date_add' => $m[3], 'expires' => $m[4]);
            }

            return true;
        }

        if (strpos($sql, 'REPLACE INTO') === 0) {
            preg_match_all('/\((\d+), "([0-9a-f]{32})", (\d), (\d), "[^"]*"\)/', $sql, $all, PREG_SET_ORDER);

            foreach ($all as $m) {
                self::$state[(int) $m[1]] = array('fingerprint' => $m[2], 'is_read' => (int) $m[3], 'is_pinned' => (int) $m[4]);
            }
        } elseif (preg_match('/^UPDATE .*WHERE `id_thread` = (\d+)/s', $sql, $m)) {
            $id = (int) $m[1];

            if (preg_match('/`fingerprint` = "([0-9a-f]{32})"/', $sql, $f)) {
                self::$state[$id]['fingerprint'] = $f[1];
            }

            if (preg_match('/`is_read` = (\d)/', $sql, $r)) {
                self::$state[$id]['is_read'] = (int) $r[1];
            }
        }

        return true;
    }
}

function pSQL($s, $html_ok = false)
{
    return addslashes((string) $s);
}

define('_DB_PREFIX_', 'ps_');

require_once dirname(__FILE__) . '/../classes/SellerThreadState.php';
require_once dirname(__FILE__) . '/../classes/SellerApiClient.php';

$failures = 0;
$checks = 0;

function check($label, $condition)
{
    global $failures, $checks;
    ++$checks;

    if ($condition) {
        echo "  ok   $label\n";
    } else {
        ++$failures;
        echo "  FAIL $label\n";
    }
}

/** Moves every cached row's download time back, as if that long had passed. */
function age_cache($seconds)
{
    foreach (Db::$cache as $key => $row) {
        Db::$cache[$key]['date_add'] = date('Y-m-d H:i:s', strtotime($row['date_add']) - $seconds);
    }
}

class RecordedClient extends SellerApiClient
{
    public $calls = array();
    public $threads = array();
    public $messages = array();
    public $down = false;

    protected function call($path, array $params, $multipart = false, $page = 1)
    {
        $this->calls[] = $path;

        if ($this->down) {
            return false;
        }

        if ($path === 'seller/threads') {
            return array('success' => true, 'threads' => array('last_page' => 1, 'data' => $this->threads));
        }

        return array('success' => true, 'messages' => array('last_page' => 1, 'data' => $this->messages));
    }
}

/** What the module's background request does, minus the rendering. */
function background_refresh(RecordedClient $client, $max_age)
{
    if (!$client->isOlderThan('allmessages', $max_age)) {
        return false;
    }

    $threads = $client->getThreads(true);
    $last = $client->getLastMessages(true);

    if (is_array($threads) && $threads) {
        SellerThreadState::sync($threads, $last);
    }

    return true;
}

Configuration::$store['PRESTASHOPAPI_KEY'] = 'k';
Configuration::$store['PRESTASHOPAPI_CACHE_TTL'] = '60';
Configuration::$store[SellerThreadState::STATE_KEY] = (string) SellerThreadState::STATE_MODEL;

$max_age = 300;
$recent = date('Y-m-d H:i:s', time() - 3 * 3600);

$client = new RecordedClient(true, '', '');
$client->threads = array(
    array('id_community_thread' => 1, 'topic' => 'A', 'date_add' => '2026-01-01 00:00:00', 'nb_messages' => 3),
    array('id_community_thread' => 2, 'topic' => 'B', 'date_add' => '2026-01-01 00:00:00', 'nb_messages' => 2),
);
$client->messages = array(
    array('id_community_thread' => 1, 'from' => 'customer', 'date_add' => $recent, 'seen' => 0, 'message' => 'x'),
    array('id_community_thread' => 2, 'from' => 'customer', 'date_add' => $recent, 'seen' => 0, 'message' => 'y'),
);

echo "age of the cached copy\n";
check('nothing cached has no age', $client->cacheAge('allmessages') === null);
check('nothing cached asks for a refresh', $client->isOlderThan('allmessages', $max_age) === true);

check('the first background request downloads', background_refresh($client, $max_age) === true);
check('both conversations are waiting', SellerThreadState::counts()['unread'] === 2);
check('a copy just downloaded is not old', $client->isOlderThan('allmessages', $max_age) === false);
check('its age is known', $client->cacheAge('allmessages') !== null && $client->cacheAge('allmessages') < 5);

$calls = count($client->calls);
check('a second Dashboard view inside the window downloads nothing', background_refresh($client, $max_age) === false
    && count($client->calls) === $calls);

echo "answered on the marketplace between two cron runs\n";
// Twenty minutes pass: far inside the 60-minute cache lifetime, so nothing else would refresh.
age_cache(1200);
$reader = new RecordedClient(false, '', '');
check('the read-only Dashboard client sees an old copy', $reader->isOlderThan('allmessages', $max_age) === true);
check('and never calls out to find that', $reader->calls === array());

// The seller answered both on the marketplace itself.
$now = date('Y-m-d H:i:s', time() - 900);
array_unshift($client->messages, array('id_community_thread' => 1, 'from' => 'seller', 'date_add' => $now, 'seen' => 0));
array_unshift($client->messages, array('id_community_thread' => 2, 'from' => 'seller', 'date_add' => $now, 'seen' => 0));
$client->threads[0]['nb_messages'] = 4;
$client->threads[1]['nb_messages'] = 3;

check('still waiting before the background request', SellerThreadState::counts()['unread'] === 2);
check('the background request downloads again', background_refresh($client, $max_age) === true);
check('nothing is waiting afterwards', SellerThreadState::counts()['unread'] === 0);
check('the copy is fresh again', $client->isOlderThan('allmessages', $max_age) === false);

echo "marketplace unreachable\n";
age_cache(1200);
$client->down = true;
background_refresh($client, $max_age);
check('a failed refresh keeps the states', SellerThreadState::counts()['unread'] === 0 && count(Db::$state) === 2);
check('and stays old, so the next view tries again', $client->isOlderThan('allmessages', $max_age) === true);

echo "wiring\n";
$module = file_get_contents(dirname(__FILE__) . '/../PrestashopAPI.php');
$template = file_get_contents(dirname(__FILE__) . '/../views/templates/admin/dashboard.tpl');
check('the module answers the dashboard action', strpos($module, "case 'dashboard':") !== false);
check('the module goes by the same cache key', strpos($module, "const DASHBOARD_AGE_KEY = 'allmessages';") !== false);
check('the hook never refreshes inline', (bool) preg_match('/function hookDisplayDashboardTop\(\).*?\$this->client\(false\)/s', $module));
check('the notice carries the refresh URL', strpos($template, 'data-psapi-refresh="{$psapi_refresh_url|escape:\'html\':\'UTF-8\'}"') !== false);
check('the script sits in a literal block', (bool) preg_match('/\{literal\}\s*\(function \(\) \{.*fetch\(url.*\{\/literal\}/s', $template));

echo "\n$checks checks, $failures failure(s)\n";
exit($failures ? 1 : 0);
