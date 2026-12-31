<?php

use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * Shows three toasts and closes two, the second while the last toast is still sliding from the first. Returns the
 * furthest that toast jumped at a removal, how far it moved in all, and how far it ended from the first closed one's spot.
 *
 * @param  array{0: int, 1: int}  $closed
 * @return array{jumped: float, moved: float, missed: float}
 */
function closeTwoToasts(AwaitableWebpage|PendingAwaitablePage $page, array $closed, int $kept): array
{
    $script = <<<'JS'
        async () => {
            const toasts = ['One', 'Two', 'Three'].map((message) => window.appToast(message, { timeout: 0 }));
            const closed = CLOSED.map((index) => toasts[index]);
            const kept = toasts[KEPT];
            const top = (toast) => toast.getBoundingClientRect().top;
            const start = top(kept);
            const target = top(closed[0]);
            const jumps = [];

            const removals = closed.map((toast) => new Promise((resolve) => {
                toast.remove = () => {
                    const before = top(kept);
                    Element.prototype.remove.call(toast);
                    queueMicrotask(() => {
                        jumps.push(Math.abs(top(kept) - before));
                        resolve();
                    });
                };
            }));
            closed[0].querySelector('.app-toast-close').click();
            await new Promise((resolve) => setTimeout(resolve, 40));
            closed[1].querySelector('.app-toast-close').click();
            await Promise.all(removals);
            await Promise.all(kept.getAnimations().map((animation) => animation.finished));

            return { jumped: Math.max(...jumps), moved: Math.abs(top(kept) - start), missed: Math.abs(top(kept) - target) };
        }
        JS;

    return $page->script(strtr($script, ['CLOSED' => json_encode($closed), 'KEPT' => $kept]));
}

it('slides the toasts below up when the ones above are closed', function () {
    $this->actingAs(createSystemAdmin());

    $slide = closeTwoToasts(visit('/')->assertPresent('[data-app-toasts]'), closed: [0, 1], kept: 2);

    expect($slide['jumped'])->toBeLessThan(1)
        ->and($slide['moved'])->toBeGreaterThan(50)
        ->and($slide['missed'])->toBeLessThan(1);
});

it('slides the toasts above down in the report builder', function () {
    [$agreement, $report] = builderReport(['title_page']);

    $slide = closeTwoToasts(openBuilder($agreement, $report), closed: [2, 1], kept: 0);

    expect($slide['jumped'])->toBeLessThan(1)
        ->and($slide['moved'])->toBeGreaterThan(50)
        ->and($slide['missed'])->toBeLessThan(1);
});
