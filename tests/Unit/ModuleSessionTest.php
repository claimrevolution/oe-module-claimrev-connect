<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use PHPUnit\Framework\TestCase;

final class ModuleSessionTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testSetGetHasRemoveUseTheNativeSessionWhenNoWrapperExists(): void
    {
        self::assertFalse(ModuleSession::has('authUserID'));
        ModuleSession::set('authUserID', 7);
        self::assertTrue(ModuleSession::has('authUserID'));
        self::assertSame(7, ModuleSession::get('authUserID'));
        ModuleSession::remove('authUserID');
        self::assertFalse(ModuleSession::has('authUserID'));
        self::assertNull(ModuleSession::get('authUserID'));
    }
}
