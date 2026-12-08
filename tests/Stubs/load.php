<?php

/**
 * Loads every stub in dependency order. support.php must come first: the
 * class stubs read ClaimRevStubState, and ServiceContainer returns
 * ClaimRevStubLogger.
 */

declare(strict_types=1);

require_once __DIR__ . '/support.php';
require_once __DIR__ . '/OpenEMR/Core/OEGlobalsBag.php';
require_once __DIR__ . '/OpenEMR/Common/Crypto/CryptoGen.php';
require_once __DIR__ . '/OpenEMR/BC/ServiceContainer.php';
require_once __DIR__ . '/OpenEMR/Common/Database/QueryUtils.php';
require_once __DIR__ . '/OpenEMR/Billing/SLEOB.php';
require_once __DIR__ . '/OpenEMR/Billing/BillingProcessor/X12RemoteTracker.php';
require_once __DIR__ . '/OpenEMR/Services/Globals/GlobalSetting.php';
// Event doubles for ReadyToBillUiTest. No other test or module code under test
// branches on these classes existing (Bootstrap's class_exists check is not unit-tested).
require_once __DIR__ . '/OpenEMR/Events/Core/TemplatePageEvent.php';
require_once __DIR__ . '/OpenEMR/Events/Core/ScriptFilterEvent.php';
require_once __DIR__ . '/OpenEMR/Events/Encounter/EncounterFormsListRenderEvent.php';
