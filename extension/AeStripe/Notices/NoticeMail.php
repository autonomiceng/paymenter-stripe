<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
namespace Paymenter\Extensions\Gateways\AeStripe\Notices;

use App\Mail\SystemMail;
use Illuminate\Mail\Mailables\Content;

/** A customer notice as an email with one link. The shared mail footer names the sender, so core's automated message line is left out. */
final class NoticeMail extends SystemMail
{
    public function __construct(string $title, string $body, string $url, string $linkLabel)
    {
        parent::__construct(['subject' => $title, 'body' => '<p>' . self::escaped($body) . '</p><p><a href="' . e($url) . '">' . self::escaped($linkLabel) . '</a></p>']);
    }

    /** Core compiles the body as a Blade template, and a notice can hold names the customer chose. */
    private static function escaped(string $words): string
    {
        return strtr(e($words), ['{' => '&#123;', '@' => '&#64;']);
    }

    public function content(): Content
    {
        return new Content(html: 'components.mail.system', with: ['body' => "<p>Hi,</p>\n\n" . $this->mail['body']]);
    }
}
