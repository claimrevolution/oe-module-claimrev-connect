<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillUi;
use PHPUnit\Framework\TestCase;

final class ReadyToBillUiTest extends TestCase
{
    private const SCRIPT = '/interface/modules/custom_modules/oe-module-claimrev-connect/public/assets/js/ready-to-bill.js';

    /** @var array<string, mixed>|null */
    private ?array $savedSession = null;
    /** @var array<string, mixed> */
    private array $savedServer = [];
    /** @var array<string, mixed> */
    private array $savedGet = [];
    /** @var array<string, mixed> */
    private array $savedPost = [];
    /** @var array<string, mixed> */
    private array $savedRequest = [];
    private mixed $savedWebroot = null;
    private mixed $savedAlert = null;
    private string|false $savedErrorLog = false;
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? null;
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $this->savedRequest = $_REQUEST;
        $this->savedWebroot = $GLOBALS['webroot'] ?? null;
        $this->savedAlert = $GLOBALS['alertmsg'] ?? null;
        $_SESSION = ['encounter' => 42];
        $_GET = $_POST = $_REQUEST = [];
        $GLOBALS['webroot'] = '';
        unset($GLOBALS['alertmsg']);
        // The listeners log swallowed faults; keep that off the test output.
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'crlog');
        $this->savedErrorLog = ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        if ($this->savedSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->savedSession;
        }
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        $_REQUEST = $this->savedRequest;
        $GLOBALS['webroot'] = $this->savedWebroot;
        $GLOBALS['alertmsg'] = $this->savedAlert;
        if ($this->savedErrorLog !== false) {
            ini_set('error_log', $this->savedErrorLog);
        }
        @unlink($this->logFile);
    }

    public function testTargetsFeeSheetAndEncounterPage(): void
    {
        self::assertTrue(ReadyToBillUi::isTargetPage('/openemr/interface/forms/fee_sheet/new.php', []));
        self::assertTrue(ReadyToBillUi::isTargetPage('/interface/patient_file/encounter/forms.php', []));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/forms/fee_sheet/review/fee_sheet_ajax.php', []));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/main/main_screen.php', []));
        self::assertFalse(ReadyToBillUi::isTargetPage('', []));
    }

    public function testTargetsFormLoadersOnlyForTheFeeSheet(): void
    {
        $fee = ['formname' => 'fee_sheet'];
        self::assertTrue(ReadyToBillUi::isTargetPage('/interface/patient_file/encounter/load_form.php', $fee));
        self::assertTrue(ReadyToBillUi::isTargetPage('/openemr/interface/patient_file/encounter/view_form.php', $fee));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/patient_file/encounter/load_form.php', ['formname' => 'vitals']));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/patient_file/encounter/view_form.php', []));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/patient_file/encounter/view_form.php', ['formname' => ['fee_sheet']]));
    }

    public function testScriptUrlIncludesTheWebroot(): void
    {
        self::assertSame(self::SCRIPT, ReadyToBillUi::scriptUrl('', 'oe-module-claimrev-connect'));
        self::assertSame('/openemr' . self::SCRIPT, ReadyToBillUi::scriptUrl('/openemr', 'oe-module-claimrev-connect'));
        self::assertSame('/openemr' . self::SCRIPT, ReadyToBillUi::scriptUrl('/openemr/', 'oe-module-claimrev-connect'));
    }

    public function testScriptParamsCarryTheSessionEncounter(): void
    {
        $fee = ['formname' => 'fee_sheet'];
        self::assertSame(['encounter' => '42'], ReadyToBillUi::scriptParams('/interface/forms/fee_sheet/new.php', [], [], '', 42));
        self::assertSame(['encounter' => '42'], ReadyToBillUi::scriptParams('/interface/patient_file/encounter/load_form.php', $fee, [], '', 42));
        self::assertSame(['encounter' => '42'], ReadyToBillUi::scriptParams('/interface/patient_file/encounter/load_form.php', $fee + ['encounter' => '42'], [], '', 42));
        self::assertSame(['encounter' => '42'], ReadyToBillUi::scriptParams('/interface/patient_file/encounter/forms.php', ['review_id' => '42'], [], '', 42));
    }

    public function testScriptParamsSkipOtherEncountersAndNonTargets(): void
    {
        $fee = ['formname' => 'fee_sheet'];
        self::assertNull(ReadyToBillUi::scriptParams('/interface/patient_file/encounter/load_form.php', $fee + ['encounter' => '7'], [], '', 42));
        self::assertNull(ReadyToBillUi::scriptParams('/interface/patient_file/encounter/view_form.php', $fee + ['encounter' => '7'], [], '', 42));
        self::assertNull(ReadyToBillUi::scriptParams('/interface/patient_file/encounter/forms.php', ['review_id' => '7'], [], '', 42));
        self::assertNull(ReadyToBillUi::scriptParams('/interface/forms/fee_sheet/new.php', [], [], '', 0));
        self::assertNull(ReadyToBillUi::scriptParams('/interface/main/main_screen.php', [], [], '', 42));
    }

    public function testScriptParamsFlagMarkAfterASuccessfulSaveOnNewPhpOnly(): void
    {
        $post = ['bn_save_stay' => 'Save Current', 'claimrev_mark_ready' => '42'];
        self::assertSame(
            ['encounter' => '42', 'mark_after_save' => '1'],
            ReadyToBillUi::scriptParams('/interface/forms/fee_sheet/new.php', [], $post, '', 42)
        );
        self::assertSame(
            ['encounter' => '42'],
            ReadyToBillUi::scriptParams('/interface/patient_file/encounter/forms.php', [], $post, '', 42)
        );
    }

    public function testShouldMarkAfterSave(): void
    {
        $post = ['bn_save_stay' => 'Save Current', 'claimrev_mark_ready' => '42'];
        self::assertTrue(ReadyToBillUi::shouldMarkAfterSave($post, '', 42));
        // checksum conflict: core set $alertmsg and skipped the save
        self::assertFalse(ReadyToBillUi::shouldMarkAfterSave($post, 'Someone else has just changed this visit.', 42));
        self::assertFalse(ReadyToBillUi::shouldMarkAfterSave(['claimrev_mark_ready' => '42', 'bn_save' => 'Save'], '', 42));
        self::assertFalse(ReadyToBillUi::shouldMarkAfterSave(['bn_save_stay' => 'Save Current'], '', 42));
        self::assertFalse(ReadyToBillUi::shouldMarkAfterSave(['bn_save_stay' => 'x', 'claimrev_mark_ready' => '7'], '', 42));
        self::assertFalse(ReadyToBillUi::shouldMarkAfterSave(['bn_save_stay' => 'x', 'claimrev_mark_ready' => ['42']], '', 42));
        self::assertFalse(ReadyToBillUi::shouldMarkAfterSave(['bn_save_stay' => 'x', 'claimrev_mark_ready' => '0'], '', 0));
    }

    public function testEncounterPanelHtml(): void
    {
        self::assertSame(
            '<div id="claimrev-ready-to-bill" class="mb-2" data-encounter="42"></div>',
            ReadyToBillUi::encounterPanelHtml('pid', null, 42)
        );
        self::assertSame(
            '<div id="claimrev-ready-to-bill" class="mb-2" data-encounter="42"></div>',
            ReadyToBillUi::encounterPanelHtml('pid', '42', 42)
        );
        self::assertSame('', ReadyToBillUi::encounterPanelHtml('gid', null, 42));
        self::assertSame('', ReadyToBillUi::encounterPanelHtml('pid', '7', 42));
        self::assertSame('', ReadyToBillUi::encounterPanelHtml('pid', null, 0));
    }

    public function testAddScriptAddsOnTargetPagesWithWebrootAndParams(): void
    {
        $GLOBALS['webroot'] = '/openemr';
        $event = new ScriptFilterEvent('new.php');
        $event->setContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, '/openemr/interface/forms/fee_sheet/new.php');
        $event->setScripts(['/existing.js']);

        (new ReadyToBillUi())->addScript($event);

        self::assertSame(['/existing.js', '/openemr' . self::SCRIPT . '?encounter=42'], $event->getScripts());
    }

    public function testAddScriptFallsBackToScriptNameAndPassesMarkFlag(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/interface/forms/fee_sheet/new.php';
        $_POST = ['bn_save_stay' => 'Save Current', 'claimrev_mark_ready' => '42'];
        $GLOBALS['alertmsg'] = '';
        $event = new ScriptFilterEvent('new.php');

        (new ReadyToBillUi())->addScript($event);

        self::assertSame([self::SCRIPT . '?encounter=42&mark_after_save=1'], $event->getScripts());
    }

    public function testAddScriptSkipsCoreAlertAndOtherPages(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/interface/forms/fee_sheet/new.php';
        $_POST = ['bn_save_stay' => 'Save Current', 'claimrev_mark_ready' => '42'];
        $GLOBALS['alertmsg'] = 'Someone else has just changed this visit.';
        $event = new ScriptFilterEvent('new.php');
        (new ReadyToBillUi())->addScript($event);
        self::assertSame([self::SCRIPT . '?encounter=42'], $event->getScripts());

        $other = new ScriptFilterEvent('main_screen.php');
        $other->setContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, '/interface/main/main_screen.php');
        (new ReadyToBillUi())->addScript($other);
        self::assertSame([], $other->getScripts());
    }

    public function testAddScriptNeverReadsTheSessionOnOtherPages(): void
    {
        // This filter runs on every page with a script list; reading the
        // session on those would be wasted work (and on 8.x touches storage).
        $reads = new \ArrayObject();
        $_SESSION = new class ($reads) implements \ArrayAccess {
            public function __construct(private readonly \ArrayObject $reads)
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                $this->reads[] = $offset;
                return false;
            }

            public function offsetGet(mixed $offset): mixed
            {
                $this->reads[] = $offset;
                return null;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };
        $other = new ScriptFilterEvent('main_screen.php');
        $other->setContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, '/interface/main/main_screen.php');

        (new ReadyToBillUi())->addScript($other);

        self::assertSame([], $other->getScripts());
        self::assertSame([], $reads->getArrayCopy());
    }

    public function testAddScriptSkipsReviewModeFromRequest(): void
    {
        $_REQUEST = ['review_id' => '7'];
        $event = new ScriptFilterEvent('forms.php');
        $event->setContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, '/interface/patient_file/encounter/forms.php');
        (new ReadyToBillUi())->addScript($event);
        self::assertSame([], $event->getScripts());
    }

    public function testAddScriptSurvivesAThrowingEvent(): void
    {
        $event = new class ('new.php') extends ScriptFilterEvent {
            public function getScripts(): array
            {
                throw new \RuntimeException('boom');
            }
        };
        $event->setContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, '/interface/forms/fee_sheet/new.php');

        (new ReadyToBillUi())->addScript($event);

        self::assertStringContainsString('ready-to-bill script skipped: boom', (string) file_get_contents($this->logFile));
    }

    public function testRenderEncounterPanelEchoesHostForIndividualEncounter(): void
    {
        ob_start();
        (new ReadyToBillUi())->renderEncounterPanel(new EncounterFormsListRenderEvent(42, 'pid'));
        self::assertSame('<div id="claimrev-ready-to-bill" class="mb-2" data-encounter="42"></div>', (string) ob_get_clean());
    }

    public function testRenderEncounterPanelSkipsGroupAndReview(): void
    {
        ob_start();
        (new ReadyToBillUi())->renderEncounterPanel(new EncounterFormsListRenderEvent(42, 'gid'));
        self::assertSame('', (string) ob_get_clean());

        $_REQUEST = ['review_id' => '7'];
        ob_start();
        (new ReadyToBillUi())->renderEncounterPanel(new EncounterFormsListRenderEvent(42, 'pid'));
        self::assertSame('', (string) ob_get_clean());
    }

    public function testRenderEncounterPanelSwallowsExceptions(): void
    {
        $event = new class (42, 'pid') extends EncounterFormsListRenderEvent {
            public function getAttendantType(): string
            {
                throw new \RuntimeException('kaboom');
            }
        };
        ob_start();
        (new ReadyToBillUi())->renderEncounterPanel($event);
        self::assertSame('', (string) ob_get_clean());
        self::assertStringContainsString('ready-to-bill panel skipped: kaboom', (string) file_get_contents($this->logFile));
    }
}
