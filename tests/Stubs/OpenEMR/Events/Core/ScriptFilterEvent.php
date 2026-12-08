<?php

declare(strict_types=1);

namespace OpenEMR\Events\Core;

/**
 * Doubles OpenEMR\Events\Core\ScriptFilterEvent. The real setScripts() runs
 * ModulesApplication::filterSafeLocalModuleFiles(); the double stores as given.
 */
class ScriptFilterEvent extends TemplatePageEvent
{
    public const EVENT_NAME = 'html.head.script.filter';

    /** @var array<int, mixed> */
    private array $scripts = [];

    /** @return array<int, mixed> */
    public function getScripts(): array
    {
        return $this->scripts;
    }

    /** @param array<int, mixed> $scripts */
    public function setScripts(array $scripts): ScriptFilterEvent
    {
        $this->scripts = $scripts;
        return $this;
    }
}
