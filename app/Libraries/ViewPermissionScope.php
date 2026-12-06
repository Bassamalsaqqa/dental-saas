<?php

namespace App\Libraries;

/**
 * Explicit single-render lifecycle scope created by BaseController::view().
 * Presentation-only: invalidated in BaseController::view()'s finally block.
 */
final class ViewPermissionScope
{
    public bool $active = true;
    public int $rendererId = 0;
    public ?string $contextKey = null;
    public ?\Closure $checker = null;
}
