<?php

/**
 * Puts the Ready-to-bill panel on the encounter page and the fee sheet.
 * Both listeners run inside core page rendering, so neither may ever throw
 * (see the v2.1.5 calendar and v2.1.7 portal incidents).
 *
 * The script learns which encounter it is for (and whether to mark right
 * after a "Save & mark ready" save) from query parameters on its own URL;
 * the encounter page host div also carries data-encounter. The endpoint
 * refuses requests whose encounter is not the session's.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;

final class ReadyToBillUi
{
    public const SCRIPT_RELATIVE_PATH = '/public/assets/js/ready-to-bill.js';

    /** Hidden field the script adds to the fee sheet form for "Save & mark ready". */
    public const MARK_FIELD = 'claimrev_mark_ready';

    private const FEE_SHEET = '/forms/fee_sheet/new.php';
    private const ENCOUNTER_PAGE = '/patient_file/encounter/forms.php';
    /** Pages that load a form by ?formname=; the fee sheet's normal entry points. */
    private const FORM_LOADERS = ['/patient_file/encounter/load_form.php', '/patient_file/encounter/view_form.php'];

    /**
     * @param array<array-key, mixed> $get
     */
    public static function isTargetPage(string $scriptName, array $get): bool
    {
        if ($scriptName === '') {
            return false;
        }
        if (str_ends_with($scriptName, self::FEE_SHEET) || str_ends_with($scriptName, self::ENCOUNTER_PAGE)) {
            return true;
        }
        return self::isFormLoader($scriptName) && ($get['formname'] ?? null) === 'fee_sheet';
    }

    public static function scriptUrl(string $webroot, string $moduleDir): string
    {
        return ModuleWeb::baseUrl($webroot, $moduleDir) . self::SCRIPT_RELATIVE_PATH;
    }

    /**
     * Query parameters for the script on this page, or null to not inject it.
     *
     * @param array<array-key, mixed> $get
     * @param array<array-key, mixed> $post
     * @return array<string, string>|null
     */
    public static function scriptParams(string $scriptName, array $get, array $post, string $alertmsg, int $sessionEncounter): ?array
    {
        if ($sessionEncounter <= 0 || !self::isTargetPage($scriptName, $get)) {
            return null;
        }
        // load_form.php lets ?encounter= (with ?pid=) override the encounter the
        // fee sheet edits; the endpoint only acts on the session encounter.
        if (self::isFormLoader($scriptName) && self::differs($get['encounter'] ?? null, $sessionEncounter)) {
            return null;
        }
        // forms.php review mode shows another encounter than the session's.
        if (str_ends_with($scriptName, self::ENCOUNTER_PAGE) && self::differs($get['review_id'] ?? null, $sessionEncounter)) {
            return null;
        }
        $params = ['encounter' => (string) $sessionEncounter];
        if (str_ends_with($scriptName, self::FEE_SHEET) && self::shouldMarkAfterSave($post, $alertmsg, $sessionEncounter)) {
            $params['mark_after_save'] = '1';
        }
        return $params;
    }

    /**
     * "Save & mark ready" posted the fee sheet with bn_save_stay plus our hidden
     * field. Mark only when that save actually ran: core sets $alertmsg on a
     * checksum conflict and then skips the save.
     *
     * @param array<array-key, mixed> $post
     */
    public static function shouldMarkAfterSave(array $post, string $alertmsg, int $sessionEncounter): bool
    {
        if ($sessionEncounter <= 0 || empty($post['bn_save_stay']) || $alertmsg !== '') {
            return false;
        }
        $requested = $post[self::MARK_FIELD] ?? null;
        return is_string($requested) && $requested === (string) $sessionEncounter;
    }

    /**
     * Host div for the encounter page, or '' when the page is not showing the
     * session's individual encounter (group encounter, or review mode on another one).
     */
    public static function encounterPanelHtml(string $attendantType, mixed $reviewId, int $sessionEncounter): string
    {
        if ($attendantType !== 'pid' || $sessionEncounter <= 0 || self::differs($reviewId, $sessionEncounter)) {
            return '';
        }
        return '<div id="claimrev-ready-to-bill" class="mb-2" data-encounter="' . attr((string) $sessionEncounter) . '"></div>';
    }

    public function addScript(ScriptFilterEvent $event): void
    {
        try {
            $scriptName = '';
            if (method_exists($event, 'getContextArgument')) {
                $scriptName = TypeCoerce::asString($event->getContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME));
            }
            if ($scriptName === '') {
                $scriptName = TypeCoerce::asString($_SERVER['SCRIPT_NAME'] ?? '');
            }
            $get = $_GET;
            if (isset($_REQUEST['review_id'])) {
                // forms.php reads review_id from $_REQUEST
                $get['review_id'] = $_REQUEST['review_id'];
            }
            // This filter runs on every page with a script list: decide on the
            // page first so other pages never touch the session.
            if (!self::isTargetPage($scriptName, $get)) {
                return;
            }
            $params = self::scriptParams(
                $scriptName,
                $get,
                $_POST,
                TypeCoerce::asString($GLOBALS['alertmsg'] ?? ''),
                TypeCoerce::asInt(ModuleSession::get('encounter'))
            );
            if ($params === null) {
                return;
            }
            // Header::createElement appends "&v=..." when the path already has a "?".
            $url = self::scriptUrl(ModuleWeb::webroot(), ModuleWeb::moduleDir()) . '?' . http_build_query($params);
            $scripts = $event->getScripts();
            $scripts[] = $url;
            $event->setScripts($scripts);
        } catch (\Throwable $e) {
            error_log('oe-module-claimrev-connect: ready-to-bill script skipped: ' . $e->getMessage());
        }
    }

    public function renderEncounterPanel(EncounterFormsListRenderEvent $event): void
    {
        try {
            echo self::encounterPanelHtml(
                TypeCoerce::asString($event->getAttendantType()),
                $_REQUEST['review_id'] ?? null,
                TypeCoerce::asInt(ModuleSession::get('encounter'))
            );
        } catch (\Throwable $e) {
            error_log('oe-module-claimrev-connect: ready-to-bill panel skipped: ' . $e->getMessage());
        }
    }

    private static function isFormLoader(string $scriptName): bool
    {
        foreach (self::FORM_LOADERS as $suffix) {
            if (str_ends_with($scriptName, $suffix)) {
                return true;
            }
        }
        return false;
    }

    /** True when $requested is given (non-empty) and is not the session encounter. */
    private static function differs(mixed $requested, int $sessionEncounter): bool
    {
        if ($requested === null || $requested === '' || $requested === '0' || $requested === 0) {
            return false;
        }
        return TypeCoerce::asInt($requested) !== $sessionEncounter;
    }
}
