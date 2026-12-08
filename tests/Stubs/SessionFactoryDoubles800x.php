<?php

/**
 * A double of core's SessionWrapperFactory shaped like OpenEMR 8.0.0 through
 * 8.0.0.3: the class exists but only has getWrapper() -- no getInstance(),
 * getActiveSession(), getActiveStorage() or setActiveSession(). Used to
 * verify ModuleSession::hasModernFactory() (and CsrfHelper/PatientContext,
 * which reuse it) fall back to the legacy $_SESSION path instead of calling
 * methods that don't exist on this shape.
 *
 * Declared only in a separate process (ModuleSessionLegacyFactoryTest):
 * declaring it here would flip every other test onto the factory-exists
 * branch (ModuleSession checks class_exists first).
 */

declare(strict_types=1);

namespace OpenEMR\Common\Session {
    class SessionWrapperFactory
    {
        public static function getWrapper(): object
        {
            return new class {
            };
        }
    }
}
