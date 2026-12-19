<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Models;

use Illuminate\Validation\Rule;
use JustinHoltWeb\Addi\Services\Reports;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Who bought an ad (Pro).
 *
 * Content, not configuration — advertisers come and go with sales, not deployments — so a table,
 * not project config. `reportKey` is mixed into the signed link to their public report; rotating
 * it revokes every link handed out so far.
 */
class Advertiser extends Model implements Stringable
{
    public ?int $id = null;

    public string $name = '';

    public string $email = '';

    public string $notes = '';

    public string $reportKey = '';

    /** Pro: `never`, `weekly` or `monthly`. */
    public string $reportFrequency = Reports::FREQUENCY_NEVER;

    /** The last day an emailed report covered (`Y-m-d`). */
    public ?string $lastReportedThrough = null;

    public ?string $dateCreated = null;

    public ?string $dateUpdated = null;

    public ?string $uid = null;

    /** A row from `addi_advertisers`. */
    public static function fromRow(object|array $row): self
    {
        $row = (array) $row;
        $advertiser = new self;
        $advertiser->id = isset($row['id']) ? (int) $row['id'] : null;
        $advertiser->name = (string) ($row['name'] ?? '');
        $advertiser->email = (string) ($row['email'] ?? '');
        $advertiser->notes = (string) ($row['notes'] ?? '');
        $advertiser->reportKey = (string) ($row['reportKey'] ?? '');
        $advertiser->reportFrequency = (string) ($row['reportFrequency'] ?? Reports::FREQUENCY_NEVER);
        $advertiser->lastReportedThrough = isset($row['lastReportedThrough']) ? substr((string) $row['lastReportedThrough'], 0, 10) : null;
        $advertiser->dateCreated = isset($row['dateCreated']) ? (string) $row['dateCreated'] : null;
        $advertiser->dateUpdated = isset($row['dateUpdated']) ? (string) $row['dateUpdated'] : null;
        $advertiser->uid = isset($row['uid']) ? (string) $row['uid'] : null;

        return $advertiser;
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:65535'],
            'reportFrequency' => [Rule::in(Reports::FREQUENCIES)],
        ];
    }

    #[Override]
    public function attributeLabels(): array
    {
        return [
            'name' => t('Name', category: 'addi'),
            'email' => t('Email', category: 'addi'),
        ];
    }

    #[Override]
    protected function checks(): void
    {
        if ($this->reportFrequency !== Reports::FREQUENCY_NEVER && $this->email === '') {
            $this->addError('email', t('Emailed reports need an email address.', category: 'addi'));
        }
    }

    public function getCpEditUrl(): string
    {
        return cp_url('addi/advertisers/'.$this->id);
    }

    public function __toString(): string
    {
        return $this->name !== '' ? $this->name : t('Advertiser', category: 'addi');
    }
}
