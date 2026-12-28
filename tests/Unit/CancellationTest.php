<?php

use App\Services\Line\DownloadLine;
use App\Support\Cancellation;
use App\Support\DownloadCancelledException;

/**
 * Have the line give $answers, one each time it is asked (an exception is
 * thrown), then the last one again. Returns what it was asked about.
 */
function lineAnswers(bool|Throwable ...$answers): ArrayObject
{
    $asked = new ArrayObject;
    app()->instance(DownloadLine::class, new class($asked, $answers) extends DownloadLine
    {
        public function __construct(private ArrayObject $asked, private array $answers) {}

        public function isCancelled(string $id, string $token): bool
        {
            $answer = $this->answers[min(count($this->asked), count($this->answers) - 1)];
            $this->asked[] = [$id, $token];

            return $answer instanceof Throwable ? throw $answer : $answer;
        }
    });

    return $asked;
}

describe('Cancellation', function () {
    it('is never requested outside a job', function () {
        $asked = lineAnswers(true);

        app(Cancellation::class)->check();

        expect(app(Cancellation::class)->requested())->toBeFalse()
            ->and($asked)->toHaveCount(0);
    });

    it('asks the line at most every 2 seconds, and no more once it is requested', function () {
        $asked = lineAnswers(false, true, false);
        $cancellation = Cancellation::for('dl-1', 'token');

        expect([$cancellation->requested(), $cancellation->requested()])->toBe([false, false])
            ->and($asked->getArrayCopy())->toBe([['dl-1', 'token']]);

        usleep(2_010_000);
        expect($cancellation->requested())->toBeTrue()
            ->and(fn () => $cancellation->check())->toThrow(DownloadCancelledException::class);

        usleep(2_010_000);
        expect($cancellation->requested())->toBeTrue()
            ->and($asked)->toHaveCount(2);
    });

    it('goes on with the download while the database can\'t answer, and asks again', function () {
        $asked = lineAnswers(new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'), true);
        $cancellation = Cancellation::for('dl-1', 'token');

        expect([$cancellation->requested(), $cancellation->requested()])->toBe([false, false])
            ->and($asked)->toHaveCount(1);

        usleep(2_010_000);
        expect($cancellation->requested())->toBeTrue();
    });
});
