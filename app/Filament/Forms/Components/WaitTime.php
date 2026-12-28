<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\Component;
use Filament\Forms\Components\Concerns\HasHelperText;

/**
 * A wait's two ends as one field on one line: "[ ] to [ ] seconds". Its two
 * TextInputs hold the state and the rules; the view draws them itself, so
 * that an error can use the whole width.
 */
class WaitTime extends Component
{
    use HasHelperText;

    protected string $view = 'filament.forms.wait-time';

    final public function __construct(string $label)
    {
        $this->label($label);
    }

    public static function make(string $label): static
    {
        $static = app(static::class, ['label' => $label]);
        $static->configure();

        return $static;
    }
}
