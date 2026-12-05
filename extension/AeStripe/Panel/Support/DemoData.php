<?php
// Synced from Domains 08c94293c3a93f4afcd4704186dc0cf420dc5ea3 Domains/Support/DemoData.php by tools/panel_sync.py. Change it in Domains and run the script again.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Gateways\AeStripe\Panel\Support;
use Illuminate\Support\HtmlString;
/** Presents explicit demo and test flags. */
final class DemoData
{
    public const TOOLTIP = 'Demo data. Seeded for testing. Nothing is sent to a registrar and no money moves.';
    /** Shared by domains of every request type and by test registrar accounts, so it names no operation. Registrar test mode is not a billing safeguard: its domains are priced and invoiced like any other. */
    public const TEST_TOOLTIP = 'Registrar test environment. Nothing is real at the registrar, but invoices are still real, and paying one charges you.';
    public static function tag(bool $inline = false, bool $test = false): HtmlString
    {
        return new HtmlString(view('gateways.ae-stripe::panel.demo-tag', ['inline' => $inline, 'test' => $test])->render());
    }
    /** Tag after a customer domain name: Demo for seeded data, else Test for a registrar test-mode registration, else nothing. */
    public static function label(bool $demo, bool $test, bool $inline = false): HtmlString
    {
        return $demo || $test ? self::tag($inline, !$demo) : new HtmlString('');
    }
}
