<?php

use App\Support\Deadline;
use App\Support\DeadlinePassedException;

describe('Deadline', function () {
    it('caps nothing when there is none', function () {
        expect(Deadline::none()->cap(6000))->toBe(6000.0)
            ->and(Deadline::none()->passed())->toBeFalse();
    });

    it('cuts a timeout to the time that is left', function () {
        $cap = Deadline::in(100)->cap(6000);

        expect($cap)->toBeGreaterThan(99.0)->toBeLessThanOrEqual(100.0)
            ->and(Deadline::in(100)->cap(30))->toBe(30.0);
    });

    it('gives a run without a timeout of its own the time that is left', function () {
        expect(Deadline::in(100)->cap(0))->toBeGreaterThan(99.0)->toBeLessThanOrEqual(100.0);
    });

    it('refuses to start a run once it has passed', function () {
        expect(Deadline::in(-1)->passed())->toBeTrue()
            ->and(fn () => Deadline::in(-1)->cap(60))->toThrow(DeadlinePassedException::class, 'ran out of time');
    });

    it('is none outside a job', function () {
        expect(app(Deadline::class)->passed())->toBeFalse()
            ->and(app(Deadline::class)->cap(60))->toBe(60.0);
    });
});
