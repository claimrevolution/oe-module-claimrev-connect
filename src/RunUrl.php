<?php

/**
 * The run URL: how it is built, and the rules ClaimRev's pinger applies before it will call it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Core\OEGlobalsBag;

/**
 * problems() mirrors the checks the ClaimRev server makes on Register
 * (https only, no user:pass@, no IP literal, no single-label host, none
 * under an internal suffix: INTERNAL_SUFFIXES), so Setup can say why before
 * calling it.
 */
final class RunUrl
{
    public const PATH = '/public/run.php';

    /** Host suffixes that never resolve publicly. */
    public const INTERNAL_SUFFIXES = ['.local', '.internal', '.localhost', '.lan', '.home.arpa', '.corp'];

    public const PROBLEM_NOT_HTTPS = 'not_https';
    public const PROBLEM_CREDENTIALS = 'credentials';
    public const PROBLEM_IP_ADDRESS = 'ip_address';
    public const PROBLEM_INTERNAL_NAME = 'internal_name';
    public const PROBLEM_NO_HOST = 'no_host';

    /**
     * @param string $siteAddress scheme and host as core resolves it (the site_addr_oath global), e.g. "https://emr.example.com";
     *        the scheme is always replaced with https://
     * @param string $webroot "" for a root install, "/openemr" style otherwise
     * @param string $siteId the OpenEMR site; anything but "default" is added as ?site=
     */
    public static function build(string $siteAddress, string $webroot, string $moduleDir, string $siteId): string
    {
        // HTTPS only: the run URL refuses anything else, so it is always shown as https://.
        $host = (string) preg_replace('#^[A-Za-z][A-Za-z0-9+.-]*://#', '', trim($siteAddress));
        $url = 'https://' . rtrim($host, '/') . ModuleWeb::baseUrl($webroot, $moduleDir) . self::PATH;
        if ($siteId !== '' && $siteId !== 'default') {
            $url .= '?site=' . rawurlencode($siteId);
        }
        return $url;
    }

    /**
     * This site's run URL. The scheme and host are core's site_addr_oath
     * global: the admin's override when set, otherwise what core resolved
     * from the request (REQUEST_SCHEME and the Host / X-Forwarded-Host
     * headers; core does not look at X-Forwarded-Proto, so neither does this).
     */
    public static function forThisSite(): string
    {
        $globals = OEGlobalsBag::getInstance();
        return self::build(
            $globals->getString('site_addr_oath'),
            ModuleWeb::webroot(),
            ModuleWeb::moduleDir(),
            SetupChecklistFacts::siteId($globals->getString('OE_SITE_DIR'))
        );
    }

    /** How ClaimRev labels this site: the OpenEMR name, plus the site id on multi-site. */
    public static function siteLabel(string $openemrName, string $siteId): string
    {
        $label = trim($openemrName) !== '' ? trim($openemrName) : 'OpenEMR';
        $suffix = $siteId !== '' && $siteId !== 'default' ? ' (' . $siteId . ')' : '';
        $room = max(1, self::SITE_LABEL_MAX - mb_strlen($suffix));
        return mb_substr(rtrim(mb_substr($label, 0, $room)) . $suffix, 0, self::SITE_LABEL_MAX);
    }

    /** ClaimRev refuses a longer site label on Register. */
    public const SITE_LABEL_MAX = 200;

    public static function isHttps(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    /**
     * Why ClaimRev would refuse this URL (PROBLEM_*), empty when it is acceptable.
     *
     * @return list<string>
     */
    public static function problems(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return [self::PROBLEM_NOT_HTTPS, self::PROBLEM_NO_HOST];
        }
        $problems = [];
        if (strtolower($parts['scheme'] ?? '') !== 'https') {
            $problems[] = self::PROBLEM_NOT_HTTPS;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $problems[] = self::PROBLEM_CREDENTIALS;
        }
        $host = strtolower($parts['host'] ?? '');
        if ($host === '') {
            $problems[] = self::PROBLEM_NO_HOST;
            return $problems;
        }
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            $problems[] = self::PROBLEM_IP_ADDRESS;
            return $problems;
        }
        $name = rtrim($host, '.');
        $internal = array_filter(self::INTERNAL_SUFFIXES, static fn (string $suffix): bool => str_ends_with($name, $suffix));
        if (!str_contains($name, '.') || $internal !== []) {
            $problems[] = self::PROBLEM_INTERNAL_NAME;
        }
        return $problems;
    }

    /** Plain-English reason for one PROBLEM_* code. */
    public static function reason(string $problem): string
    {
        return match ($problem) {
            self::PROBLEM_NOT_HTTPS => 'The run URL must use https://. ClaimRev only calls sites over HTTPS.',
            self::PROBLEM_CREDENTIALS => 'The run URL must not contain a user name or password.',
            self::PROBLEM_IP_ADDRESS => 'The run URL uses an IP address. ClaimRev needs a public host name (e.g. emr.yourpractice.com).',
            self::PROBLEM_INTERNAL_NAME => 'The run URL uses an internal host name (a single name, or one ending in .local, .internal, .localhost, .lan, .home.arpa or .corp). ClaimRev needs a public host name.',
            self::PROBLEM_NO_HOST => 'The run URL has no host name.',
            default => 'The run URL is not accepted by ClaimRev.',
        };
    }
}
