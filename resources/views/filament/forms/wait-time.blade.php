{{-- Laid out with inline styles where Filament's stylesheet has no class for it. --}}
@php
    [$shortest, $longest] = $getChildComponentContainer()->getComponents();
    $labelId = "{$shortest->getId()}-group-label";
@endphp

<div data-field-wrapper class="fi-fo-field-wrp grid gap-y-2" role="group" aria-labelledby="{{ $labelId }}">
    <div class="flex items-center gap-x-3">
        <x-filament-forms::field-wrapper.label tag="div" :id="$labelId" :required="$shortest->isMarkedAsRequired()">
            {{ $getLabel() }}
        </x-filament-forms::field-wrapper.label>
    </div>

    <div class="flex items-center text-sm text-gray-950 dark:text-white" style="gap: 0.5rem">
        @foreach ([[$shortest, 'to'], [$longest, 'seconds']] as [$field, $after])
            <x-filament::input.wrapper :valid="! $errors->has($field->getStatePath())" style="flex: 0 1 5.5rem; min-width: 4rem">
                <x-filament::input
                    :attributes="
                        \Filament\Support\prepare_inherited_attributes($field->getExtraInputAttributeBag())
                            ->merge([
                                'aria-label' => $field->getLabel(),
                                'disabled' => $field->isDisabled(),
                                'id' => $field->getId(),
                                'inputmode' => $field->getInputMode(),
                                'max' => $field->getMaxValue(),
                                'min' => $field->getMinValue(),
                                'placeholder' => $field->getPlaceholder(),
                                'required' => $field->isRequired(),
                                'step' => $field->getStep(),
                                'type' => $field->getType(),
                                $field->applyStateBindingModifiers('wire:model') => $field->getStatePath(),
                            ], escape: false)
                    "
                />
            </x-filament::input.wrapper>

            <span>{{ $after }}</span>
        @endforeach
    </div>

    @foreach ([$shortest, $longest] as $field)
        @error($field->getStatePath())
            <x-filament-forms::field-wrapper.error-message>{{ $message }}</x-filament-forms::field-wrapper.error-message>
        @enderror
    @endforeach

    @if (filled($getHelperText()))
        <x-filament-forms::field-wrapper.helper-text>{{ $getHelperText() }}</x-filament-forms::field-wrapper.helper-text>
    @endif
</div>
