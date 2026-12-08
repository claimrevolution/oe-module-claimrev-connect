<?php

declare(strict_types=1);

namespace OpenEMR\Events\Core;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Doubles OpenEMR\Events\Core\TemplatePageEvent: just the context-argument API
 * the module reads. Twig template/variables are left out.
 */
class TemplatePageEvent extends Event
{
    public const CONTEXT_ARGUMENT_SCRIPT_NAME = 'script_name';

    /** @var array<string, mixed> */
    private array $context = [];

    public function __construct(private string $pageName)
    {
    }

    public function getPageName(): string
    {
        return $this->pageName;
    }

    public function getContextArgument(mixed $key): mixed
    {
        return $this->context[$key] ?? null;
    }

    public function setContextArgument(string $key, mixed $value): void
    {
        $this->context[$key] = $value;
    }
}
