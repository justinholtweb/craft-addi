<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Mail;

use CraftCms\Cms\Email\Data\MailSettings;
use CraftCms\Cms\Email\Mailables\CraftMailable;
use Override;
use Symfony\Component\Mime\Email;

/**
 * An advertiser's report email. Settings → Email supplies the sender, mailer and reply-to; the
 * plugin's “From name” setting, when set, replaces only the name.
 */
class ReportMail extends CraftMailable
{
    public function __construct(
        string $subject,
        private readonly string $htmlBody,
        private readonly string $textBody,
        private readonly ?string $fromName = null,
    ) {
        $this->subject($subject);
    }

    public function build(): static
    {
        return $this
            ->html($this->htmlBody)
            ->withSymfonyMessage(fn (Email $message) => $message->text($this->textBody));
    }

    #[Override]
    protected function applyEmailSettings(): MailSettings
    {
        $resolved = parent::applyEmailSettings();

        if ($this->fromName !== null && $this->fromName !== '' && $resolved->fromEmail) {
            $this->from = [];
            $this->from($resolved->fromEmail, $this->fromName);
        }

        return $resolved;
    }
}
