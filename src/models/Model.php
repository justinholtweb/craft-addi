<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Models;

use CraftCms\Cms\Component\Component;

/**
 * Base for Addi's models.
 *
 * Craft 6 validates components with Laravel rules (`getRules()`). The checks that don't fit a
 * rule string — "a handle that's free", "refresh no more often than every 30 seconds", "list at
 * least one URI" — live in `checks()`, which runs after the rules on every full `validate()`.
 * Unlike Yii's inline validators these always run, empty attribute or not, which is what the
 * Craft 5 version needed `skipOnEmpty => false` for.
 */
abstract class Model extends Component
{
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        parent::validate($attributeNames, $clearErrors);

        if ($attributeNames === null) {
            $this->checks();
        }

        return $this->errors()->isEmpty();
    }

    public function addError(string $attribute, string $message): void
    {
        $this->errors()->add($attribute, $message);
    }

    public function hasErrors(?string $attribute = null): bool
    {
        return $attribute === null ? $this->errors()->isNotEmpty() : $this->errors()->has($attribute);
    }

    /**
     * @return array<string, list<string>>
     */
    public function getErrors(): array
    {
        /** @var array<string, list<string>> */
        return $this->errors()->getMessages();
    }

    /**
     * Cross-field validation, run after the rules. Report problems with `addError()`.
     */
    protected function checks(): void {}
}
