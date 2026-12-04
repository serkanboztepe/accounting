<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}

        <div class="flex gap-3">
            <x-filament::button type="submit">Kaydet</x-filament::button>
            <x-filament::button tag="a" color="gray" :href="url()->previous()">Vazgeç</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
