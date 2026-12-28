<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
namespace Paymenter\Extensions\Gateways\AeStripe\Notices;

use App\Mail\SystemMail;
use Illuminate\Mail\Mailables\Content;

/** A customer notice as an email: its title as the heading, the words, one button. $more is what only the email has room for. $held: a dispute holds the account, which a host's view can read. */
final class NoticeMail extends SystemMail
{
    public function __construct(string $title, string $body, string $url, string $linkLabel, string $more = '', private bool $held = false)
    {
        $lines = array_filter([$body, $more], fn (string $line): bool => $line !== '');
        parent::__construct(['subject' => $title, 'body' => '<h1>' . self::escaped($title) . "</h1>\n\n" . implode("\n\n", array_map(fn (string $line): string => '<p>' . self::escaped($line) . '</p>', $lines))
            . "\n\n" . '<div class="notice action"><a class="button button-blue" href="' . e($url) . '">' . self::escaped($linkLabel) . '</a></div>']);
    }

    /** Core compiles the body as a Blade template, and a notice can hold names the customer chose. */
    private static function escaped(string $words): string
    {
        return strtr(e($words), ['{' => '&#123;', '@' => '&#64;']);
    }

    /** The view of Paymenter's customer emails. Its system view is for staff. */
    public function content(): Content
    {
        return new Content(html: 'components.mail.base', with: ['body' => $this->mail['body'], 'data' => [], 'held' => $this->held]);
    }
}
