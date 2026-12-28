<?php

namespace App\Filament\Forms;

use App\Filament\Forms\Components\WaitTime;
use App\Services\Line\SiteLimits;
use Closure;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

/**
 * The inputs for a site's download limits, shared by the defaults on the
 * settings page and each site's own form.
 */
final class DownloadLimitFields
{
    public static function simultaneous(string $name): TextInput
    {
        return TextInput::make($name)
            ->integer()
            ->minValue(1)
            ->maxValue(SiteLimits::MAX_SIMULTANEOUS)
            ->extraAttributes(['style' => 'width: 5.5rem']);
    }

    /**
     * The downloads at once and the wait: side by side where there is room.
     */
    public static function row(TextInput $simultaneous, WaitTime $wait): Grid
    {
        return Grid::make(['default' => 1, 'sm' => 2])->schema([$simultaneous, $wait]);
    }

    /**
     * The visible label is shared, so each of the two inputs has a name of
     * its own for screen readers.
     */
    public static function waitTime(string $label, TextInput $shortest, TextInput $longest): WaitTime
    {
        $shortestName = $shortest->getName();

        return WaitTime::make($label)->schema([
            self::seconds($shortest)
                ->label('Shortest wait'),
            self::seconds($longest)
                ->label('Longest wait')
                ->rules([fn (Get $get): Closure => self::notShorterThan($get($shortestName))]),
        ]);
    }

    public static function notShorterThan(mixed $shortest): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($shortest): void {
            if (is_numeric($shortest) && is_numeric($value) && $value < $shortest) {
                $fail('The longest wait can\'t be shorter than the shortest.');
            }
        };
    }

    private static function seconds(TextInput $input): TextInput
    {
        return $input
            ->integer()
            ->minValue(0)
            ->maxValue(SiteLimits::MAX_WAIT_SECONDS);
    }
}
