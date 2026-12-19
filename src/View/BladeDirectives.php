<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\View;

use Illuminate\Support\Facades\Blade;
use JustinHoltWeb\Addi\Twig\AddiVariable;

/**
 * Blade's doors onto {@see AddiVariable}, which Twig uses too — one implementation, two engines.
 *
 * - `@addiPlacement('sidebar')`, `@addiGroup('house')`, `@addiAd('summer-sale')`
 * - `@addiContent($entry->body)` — the content placements, applied to that content
 * - `@addiAmpPlacement('sidebar')`, `@addiAmpHead`, `@addiRuntime`
 *
 * `$addi->placement('sidebar')` (the template global) and `$craft->addi()->placement('sidebar')`
 * work as well.
 */
final class BladeDirectives
{
    public static function register(): void
    {
        $call = static fn (string $method, string $expression): string => '<?php echo app(\\'.AddiVariable::class."::class)->{$method}({$expression}); ?>";

        Blade::directive('addiPlacement', static fn (string $expression): string => $call('placement', $expression));
        Blade::directive('addiGroup', static fn (string $expression): string => $call('group', $expression));
        Blade::directive('addiAd', static fn (string $expression): string => $call('ad', $expression));
        Blade::directive('addiContent', static fn (string $expression): string => $call('content', $expression));
        Blade::directive('addiAmpPlacement', static fn (string $expression): string => $call('ampPlacement', $expression));
        Blade::directive('addiAmpHead', static fn (string $expression): string => $call('ampHead', ''));
        Blade::directive('addiRuntime', static fn (string $expression): string => $call('runtime', $expression));
    }
}
