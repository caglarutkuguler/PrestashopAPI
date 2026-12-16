<?php
/**
 * @author    MEG Venture <info@megventure.com>
 * @copyright 2019-2026 MEG Venture & Consulting Ltd.
 * @license   https://opensource.org/licenses/MIT MIT License
 *
 * Guards the 2.1.0 review-request line.
 *
 * Runs without PrestaShop: Configuration and Tools are stubbed, so the whole
 * file is `php tests/ReviewNudgeTest.php` and nothing else. The module file
 * itself is too entangled with the shop to load here, so the install /
 * uninstall / getContent wiring is verified against the source instead.
 *
 * What it is here to catch: the line must stay silent for the first 21 days
 * (including right after the 2.1.0 upgrade), must go away forever on a click
 * or a dismiss, must give up after three unanswered displays, must send the
 * merchant to this module's own review form on megventure.com in the
 * back-office language, and uninstall must remove exactly its three keys.
 */
if (!defined('_PS_VERSION_')) {
    // Only the CLI harness may run without the shop; a web hit exits here.
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('_PS_VERSION_', '8.1.0');
}

class Configuration
{
    public static $store = [];
    public static function get($k, $l = null, $s = null, $sh = null, $default = false)
    {
        return array_key_exists($k, self::$store) ? self::$store[$k] : false;
    }
    public static function updateValue($k, $v)
    {
        self::$store[$k] = is_bool($v) ? ($v ? '1' : '0') : (string) $v;
        return true;
    }
    public static function updateGlobalValue($k, $v)
    {
        return self::updateValue($k, $v);
    }
    public static function deleteByName($k)
    {
        unset(self::$store[$k]);
        return true;
    }
}

class Tools
{
    public static $values = [];
    public static $redirectedTo = null;
    public static function getValue($k, $d = false)
    {
        return array_key_exists($k, self::$values) ? self::$values[$k] : $d;
    }
    public static function redirect($url) { self::$redirectedTo = $url; }
}

require_once dirname(__DIR__) . '/classes/MegVentureReviewNudge.php';

/** What render()/handleRequest() actually receive: the module, for l() and the BO language. */
class FakeNudgeModule
{
    public $context;
    public function __construct($iso = 'tr')
    {
        $this->context = new stdClass();
        $this->context->language = new stdClass();
        $this->context->language->iso_code = $iso;
    }
    public function l($s, $specific = false) { return $s; }
}

$fail = 0;
function ok($cond, $label) {
    global $fail;
    if ($cond) { echo "  ok   $label\n"; } else { echo "  FAIL $label\n"; $fail++; }
}

const DAY = 86400;
$configureUrl = 'index.php?controller=AdminModules&configure=PrestashopAPI';
$fake = new FakeNudgeModule('tr');

echo "1) Keys carry the module prefix, URL is this module's own review form\n";
$keys = PrestashopAPIReviewNudge::configurationKeys();
ok(count($keys) === 3, 'exactly three configuration keys');
$unprefixed = array_filter($keys, function ($k) { return strpos($k, 'PRESTASHOPAPI_') !== 0; });
ok($unprefixed === [], 'all three carry the PRESTASHOPAPI_ prefix (' . implode(', ', $keys) . ')');
ok(PrestashopAPIReviewNudge::REVIEW_URL === 'https://megventure.com/{lang}/testimonials/write?id_product=91',
   'REVIEW_URL targets product id 91 on megventure.com');

echo "\n2) Fresh timestamp: hidden on day 0\n";
Configuration::$store = [];
ok(PrestashopAPIReviewNudge::onInstall(), 'onInstall() succeeds');
$installedAt = (int) Configuration::get('PRESTASHOPAPI_REVIEW_INSTALLED_AT');
ok($installedAt > 0 && abs(time() - $installedAt) < 5, 'onInstall() wrote the installed-at timestamp');
ok(!PrestashopAPIReviewNudge::shouldDisplay(), 'hidden on the day of install');
ok(PrestashopAPIReviewNudge::render($fake, $configureUrl) === '', 'render() returns nothing on day 0');
ok((int) Configuration::get('PRESTASHOPAPI_REVIEW_DISPLAYS') === 0, 'a hidden page view does not count as a display');

echo "\n3) Quiet period: day 20 hidden, day 21 shown\n";
Configuration::$store['PRESTASHOPAPI_REVIEW_INSTALLED_AT'] = (string) (time() - 20 * DAY);
ok(!PrestashopAPIReviewNudge::shouldDisplay(), 'day 20: hidden');
Configuration::$store['PRESTASHOPAPI_REVIEW_INSTALLED_AT'] = (string) (time() - 21 * DAY);
ok(PrestashopAPIReviewNudge::shouldDisplay(), 'day 21: shown');
Configuration::$store['PRESTASHOPAPI_REVIEW_INSTALLED_AT'] = (string) (time() - 100 * DAY);
ok(PrestashopAPIReviewNudge::shouldDisplay(), 'day 100, never answered: still shown');

echo "\n4) The line itself\n";
$html = PrestashopAPIReviewNudge::render($fake, $configureUrl);
ok(strpos($html, 'Happy with this module?') !== false, 'render() contains the request text');
ok(strpos($html, 'prestashopapi_review_go=1') !== false, 'render() contains the review link');
ok(strpos($html, 'prestashopapi_review_dismiss=1') !== false, 'render() contains the dismiss link');
ok(strpos($html, 'megventure.com') === false, 'no direct external URL in the HTML (click routes through the configure page)');
ok((int) Configuration::get('PRESTASHOPAPI_REVIEW_DISPLAYS') === 1, 'the view was counted');

echo "\n5) Three unanswered displays, hidden on the fourth\n";
Configuration::$store['PRESTASHOPAPI_REVIEW_DISPLAYS'] = '0';
ok(PrestashopAPIReviewNudge::render($fake, $configureUrl) !== '', 'display 1 shown');
ok(PrestashopAPIReviewNudge::render($fake, $configureUrl) !== '', 'display 2 shown');
ok(PrestashopAPIReviewNudge::render($fake, $configureUrl) !== '', 'display 3 shown');
ok(PrestashopAPIReviewNudge::render($fake, $configureUrl) === '', 'display 4: given up');
ok((int) Configuration::get('PRESTASHOPAPI_REVIEW_DISPLAYS') === 3, 'counter stopped at 3');

echo "\n6) A form-POST re-render is shown but not counted\n";
Configuration::$store['PRESTASHOPAPI_REVIEW_DISPLAYS'] = '1';
$_POST['submitModuleSettings'] = '1';
ok(PrestashopAPIReviewNudge::render($fake, $configureUrl) !== '', 'still shown while saving settings');
ok((int) Configuration::get('PRESTASHOPAPI_REVIEW_DISPLAYS') === 1, 'but the save re-render did not burn a display');
$_POST = [];

echo "\n7) Dismissed: hidden forever\n";
Configuration::$store['PRESTASHOPAPI_REVIEW_DISPLAYS'] = '0';
Tools::$values = ['prestashopapi_review_dismiss' => '1'];
$banner = PrestashopAPIReviewNudge::handleRequest($fake);
Tools::$values = [];
ok(strpos($banner, 'we will not ask again') !== false, 'dismiss answers with a confirmation');
ok((int) Configuration::get('PRESTASHOPAPI_REVIEW_DISMISSED') === 1, 'dismissed flag written');
ok(!PrestashopAPIReviewNudge::shouldDisplay(), 'hidden right after dismissing');
Configuration::$store['PRESTASHOPAPI_REVIEW_INSTALLED_AT'] = (string) (time() - 365 * DAY);
ok(!PrestashopAPIReviewNudge::shouldDisplay(), 'hidden a year later too');

echo "\n8) Review link clicked: recorded, redirected, hidden forever\n";
Configuration::$store = ['PRESTASHOPAPI_REVIEW_INSTALLED_AT' => (string) (time() - 30 * DAY)];
Tools::$redirectedTo = null;
Tools::$values = ['prestashopapi_review_go' => '1'];
PrestashopAPIReviewNudge::handleRequest($fake);
Tools::$values = [];
ok(Tools::$redirectedTo === 'https://megventure.com/tr/testimonials/write?id_product=91',
   'redirected to the review form in the BO language (' . Tools::$redirectedTo . ')');
ok(!PrestashopAPIReviewNudge::shouldDisplay(), 'never shown again after the click');
ok(PrestashopAPIReviewNudge::reviewUrl('xx') === 'https://megventure.com/en/testimonials/write?id_product=91',
   'a language megventure.com does not serve falls back to en');

echo "\n9) Upgrade path: no timestamp -> gets one, not shown immediately\n";
require_once dirname(__DIR__) . '/upgrade/upgrade-2.1.0.php';
Configuration::$store = ['PRESTASHOPAPI_OTHER' => '1']; // a 2.0.0 shop: no review keys at all
ok(upgrade_module_2_1_0(null) === true, 'upgrade script succeeds');
$stamp = (int) Configuration::get('PRESTASHOPAPI_REVIEW_INSTALLED_AT');
ok($stamp > 0 && abs(time() - $stamp) < 5, 'missing timestamp was written with the current time');
ok(!PrestashopAPIReviewNudge::shouldDisplay(), 'not shown immediately after upgrading');
Configuration::$store['PRESTASHOPAPI_REVIEW_INSTALLED_AT'] = '12345';
upgrade_module_2_1_0(null);
ok(Configuration::get('PRESTASHOPAPI_REVIEW_INSTALLED_AT') === '12345', 'an existing timestamp is never overwritten');

echo "\n10) onUninstall removes the three keys and touches nothing else\n";
Configuration::$store = [
    'PRESTASHOPAPI_REVIEW_INSTALLED_AT' => '12345',
    'PRESTASHOPAPI_REVIEW_DISMISSED' => '1',
    'PRESTASHOPAPI_REVIEW_DISPLAYS' => '2',
    'PRESTASHOPAPI_OTHER' => 'tok',
    'theme' => 'another-modules-value',
    'MEGTESTIMONIAL_WHO' => 'another-modules-value',
];
PrestashopAPIReviewNudge::onUninstall();
$reviewLeft = array_filter(array_keys(Configuration::$store), function ($k) { return strpos($k, 'PRESTASHOPAPI_REVIEW_') === 0; });
ok($reviewLeft === [], 'onUninstall() removed all three review keys');
ok(Configuration::get('PRESTASHOPAPI_OTHER') === 'tok', 'the module\'s other keys were left for the module');
ok(Configuration::get('theme') === 'another-modules-value', 'a bare foreign key was not touched');
ok(Configuration::get('MEGTESTIMONIAL_WHO') === 'another-modules-value', 'another module\'s prefixed key was not touched');

echo "\n11) Wiring: the module file actually calls the nudge\n";
$src = (string) file_get_contents(dirname(__DIR__) . '/PrestashopAPI.php');
ok(strpos($src, 'PrestashopAPIReviewNudge::onInstall()') !== false, 'install() calls onInstall()');
ok(strpos($src, 'PrestashopAPIReviewNudge::onUninstall()') !== false, 'uninstall() calls onUninstall()');
ok(strpos($src, 'PrestashopAPIReviewNudge::handleRequest($this)') !== false, 'getContent() routes the two links');
ok(strpos($src, 'PrestashopAPIReviewNudge::render(') !== false, 'getContent() renders the line');
ok(is_file(dirname(__DIR__) . '/upgrade/upgrade-2.1.0.php'), 'upgrade-2.1.0.php ships');

echo "\n" . ($fail === 0 ? "OK - all passed\n" : "$fail test(s) FAILED\n");
exit($fail === 0 ? 0 : 1);
