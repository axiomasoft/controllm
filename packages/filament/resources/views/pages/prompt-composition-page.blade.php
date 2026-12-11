<x-filament-panels::page>
    <x-filament::section :heading="__('controllm::controllm.prompt_composition.step_selection')">
        <div class="grid gap-4 md:grid-cols-2">
            <label class="fi-fo-field-wrp-label">
                <span class="fi-fo-field-wrp-label">{{ __('controllm::controllm.prompt_composition.document_type') }}</span>
                <select wire:model.live="documentType" class="fi-select-input mt-1 block w-full rounded-lg">
                    @foreach ($this->documentTypeOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="fi-fo-field-wrp-label">
                <span class="fi-fo-field-wrp-label">{{ __('controllm::controllm.prompt_composition.step') }}</span>
                <select wire:model.live="step" class="fi-select-input mt-1 block w-full rounded-lg">
                    @foreach ($this->stepOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
    </x-filament::section>

    @php($step = $this->selectedPromptStep())
    @php($composed = $this->composedPrompt())
    @php($prompts = $this->participatingPrompts())

    <x-filament::section class="mt-6" :heading="__('controllm::controllm.prompt_composition.current_rules')">
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ __('controllm::controllm.prompt_composition.composition_chain') }}:
            <span class="font-mono">{{ implode(' → ', array_map(static fn ($chainStep) => $chainStep->value, $step->compositionChain())) }}</span>
        </p>

        <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b text-gray-600 dark:text-gray-300">
                    <tr>
                        <th class="p-2">{{ __('controllm::controllm.prompt_composition.key') }}</th>
                        <th class="p-2">{{ __('controllm::controllm.prompt_composition.step') }}</th>
                        <th class="p-2">{{ __('controllm::controllm.prompt_composition.version') }}</th>
                        <th class="p-2">{{ __('controllm::controllm.common.priority') }}</th>
                        <th class="p-2">{{ __('controllm::controllm.prompt_composition.canonical') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($prompts as $prompt)
                        <tr class="border-b">
                            <td class="p-2 font-mono">{{ $prompt->key }}</td>
                            <td class="p-2 font-mono">{{ $prompt->step }}</td>
                            <td class="p-2">{{ $prompt->version }}</td>
                            <td class="p-2">{{ $prompt->priority }}</td>
                            <td class="p-2">{{ $prompt->is_protected ? __('controllm::controllm.common.yes') : __('controllm::controllm.common.no') }}</td>
                        </tr>
                    @empty
                        <tr><td class="p-2" colspan="5">{{ __('controllm::controllm.prompt_composition.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <h3 class="mt-6 text-base font-semibold">{{ __('controllm::controllm.prompt_composition.composed_text') }}</h3>
        <pre style="white-space: pre-wrap; overflow-wrap: anywhere; max-width: 100%; overflow-x: auto" class="mt-3 whitespace-pre-wrap rounded-lg bg-gray-950 p-4 font-mono text-sm text-gray-100">{{ $composed->systemPart }}</pre>

        <h3 class="mt-6 text-base font-semibold">{{ __('controllm::controllm.prompt_composition.version_map') }}</h3>
        <pre style="white-space: pre-wrap; overflow-wrap: anywhere; max-width: 100%; overflow-x: auto" class="mt-3 whitespace-pre-wrap rounded-lg bg-gray-100 p-4 font-mono text-sm dark:bg-gray-900">{{ json_encode($composed->promptVersionSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
    </x-filament::section>

    <x-filament::section class="mt-6" :heading="__('controllm::controllm.prompt_composition.boundary_heading')">
        <p class="text-sm text-gray-700 dark:text-gray-300">
            {{ __('controllm::controllm.prompt_composition.boundary_text') }}
            @if ($subjectUrl = $this->subjectInspectionUrl())
                <a class="text-primary-600 underline" href="{{ $subjectUrl }}">{{ __('controllm::controllm.prompt_composition.subject_link_label') }}</a>
            @endif
        </p>
    </x-filament::section>
</x-filament-panels::page>
