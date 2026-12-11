<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

// Simulate PCRE's documented null result only where the saved-card notice patches the rendered page.
final class RenderFailure
{
    public static int $hits = 0;
}

function preg_replace_callback(...$arguments)
{
    ++RenderFailure::$hits;
    return null;
}
