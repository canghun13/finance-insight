<?php

namespace App\Services;

/** The project root is supplied by Laravel, never by a command argument. */
class BuildCleanupContext
{
    public function project(): string { return base_path(); }
}
