<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Elements\Validation;

use CraftCms\Cms\Element\Validation\ElementRules;
use Illuminate\Validation\Rule;
use JustinHoltWeb\Addi\Elements\Ad;
use Override;

use function CraftCms\Cms\t;

/**
 * The single-attribute rules for ads. The checks that look at several attributes, or that must run
 * when a value is empty — the code permission, the image, the network settings, targeting — are in
 * {@see Ad::afterValidate()}, so every save path meets them.
 *
 * @extends ElementRules<Ad>
 *
 * @property Ad $subject
 */
class AdRules extends ElementRules
{
    /** @return array<string, mixed> */
    #[Override]
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'handle' => ['required', 'string', 'max:255', 'regex:/^[a-z][a-z0-9\-]*$/'],
            'type' => ['required', Rule::in(Ad::TYPES)],
            'rel' => ['nullable', 'regex:/^[a-z ]*$/'],
            'consent' => ['nullable', 'regex:/^[a-z_\-]*$/'],
            'weight' => ['integer', 'min:0', 'max:1000'],
            'width' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'height' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'maxImpressions' => ['nullable', 'integer', 'min:1'],
            'maxClicks' => ['nullable', 'integer', 'min:1'],
            'altText' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    #[Override]
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'handle.regex' => t('Handles start with a letter and contain only lowercase letters, numbers and hyphens.', category: 'addi'),
        ];
    }
}
