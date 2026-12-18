<?php

namespace App\Modules;

/**
 * Raised when a module is deactivated, so pending deliveries, its suggestions and its hints of documents can be dropped.
 */
final class ModuleDeactivated
{
    public function __construct(public readonly int $moduleId) {}
}
