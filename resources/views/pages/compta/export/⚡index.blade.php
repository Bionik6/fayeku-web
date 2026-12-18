<?php

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use App\Models\Auth\Company;
use App\Enums\Compta\ExportFormat;
use App\Models\Compta\ExportHistory;
use App\Services\Compta\PortfolioService;
use App\Services\Compta\ExportService;
use App\Models\PME\Invoice;

new #[Title('Export groupé')] class extends Component {
    public ?Company $firm = null;

    #[Url] public string $searchClient = '';

    // ─── Modal state ──────────────────────────────────────────────────────
    public string $exportPeriod = '';

    public string $exportFormat = 'excel';

    public string $clientSelection = 'all';

    /** @var array<int, string> */
    public array $selectedClientIds = [];

    public function mount(): void
    {
        $this->firm = auth()->user()->accountantFirm();
    }

    // ─── Computed ─────────────────────────────────────────────────────────

    /** @return Collection<int, ExportHistory> */
    #[Computed]
    public function exportHistories(): Collection
    {
        if (! $this->firm) {
            return collect();
        }

        return ExportHistory::query()
            ->where('firm_id', $this->firm->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->with('user')
            ->get();
    }

    /** @return Collection<int, Company> */
    #[Computed]
    public function clients(): Collection
    {
        if (! $this->firm) {
            return collect();
        }

        $smeIds = app(PortfolioService::class)->activeSmeIds($this->firm);
        $query = Company::whereIn('id', $smeIds)->orderBy('name');

        if ($this->searchClient !== '') {
            $term = mb_strtolower($this->searchClient);
            $query->whereRaw('LOWER(name) LIKE ?', ["%{$term}%"]);
        }

        return $query->get();
    }

    /** @return array<int, array{value: string, label: string, type: string}> */
    #[Computed]
    public function exportPeriods(): array
    {
        $year = now()->year;
        $periods = [];

        for ($m = (int) now()->month; $m >= 1; $m--) {
            $date = now()->setMonth($m)->startOfMonth();
            $periods[] = [
                'value' => $date->format('Y-m'),
                'label' => format_month($date),
                'type' => 'Mois',
            ];
        }

        $quarterLabels = ['T1' => [1, 3], 'T2' => [4, 6], 'T3' => [7, 9], 'T4' => [10, 12]];
        foreach ($quarterLabels as $label => [$from, $to]) {
            if ($from <= now()->month) {
                $periods[] = [
                    'value' => $year.'-'.$label,
                    'label' => $label.' '.$year,
                    'type' => 'Trimestre',
                ];
            }
        }

        $periods[] = ['value' => $year.'-S1', 'label' => 'S1 '.$year, 'type' => 'Semestre'];
        if (now()->month > 6) {
            $periods[] = ['value' => $year.'-S2', 'label' => 'S2 '.$year, 'type' => 'Semestre'];
        }

        $periods[] = ['value' => (string) $year, 'label' => 'Année '.$year, 'type' => 'Année'];

        return $periods;
    }

    #[Computed]
    public function exportInvoiceCount(): int
    {
        if (empty($this->exportPeriod)) {
            return 0;
        }

        return $this->exportFilteredInvoices()->count();
    }

    #[Computed]
    public function selectedClientsCount(): int
    {
        return count($this->resolveClientIds());
    }

    // ─── Actions ──────────────────────────────────────────────────────────

    public function mountExportModal(): void
    {
        $this->exportPeriod = now()->format('Y-m');
        $this->exportFormat = 'excel';
        $this->clientSelection = 'all';
        $this->selectedClientIds = [];
        unset($this->exportInvoiceCount);
        unset($this->selectedClientsCount);

        $this->modal('export-groupe')->show();
    }

    public function updatedExportPeriod(): void
    {
        unset($this->exportInvoiceCount);
    }

    public function updatedClientSelection(): void
    {
        if ($this->clientSelection === 'all') {
            $this->selectedClientIds = [];
        }
        unset($this->exportInvoiceCount);
        unset($this->selectedClientsCount);
    }

    public function updatedSelectedClientIds(): void
    {
        unset($this->exportInvoiceCount);
        unset($this->selectedClientsCount);
    }

    public function toggleClient(string $id): void
    {
        if (in_array($id, $this->selectedClientIds)) {
            $this->selectedClientIds = array_values(array_filter(
                $this->selectedClientIds,
                fn (string $cid) => $cid !== $id
            ));
        } else {
            $this->selectedClientIds[] = $id;
        }

        unset($this->exportInvoiceCount);
        unset($this->selectedClientsCount);
    }

    public function toggleAllClients(): void
    {
        if (! $this->firm) {
            return;
        }

        $allIds = app(PortfolioService::class)->activeSmeIds($this->firm)->toArray();

        if (count($this->selectedClientIds) === count($allIds)) {
            $this->selectedClientIds = [];
        } else {
            $this->selectedClientIds = $allIds;
        }

        unset($this->exportInvoiceCount);
        unset($this->selectedClientsCount);
    }

    public function generateExport(): void
    {
        if (! $this->firm || empty($this->exportPeriod)) {
            return;
        }

        $clientIds = $this->resolveClientIds();

        if (empty($clientIds)) {
            return;
        }

        $format = ExportFormat::from($this->exportFormat);

        if ($format !== ExportFormat::Excel) {
            $this->modal('export-groupe')->close();
            $this->dispatch('toast', type: 'warning', title: __('Le format :format n\'est pas encore disponible.', ['format' => strtoupper($format->value)]));

            return;
        }

        $exportHistory = ExportHistory::create([
            'firm_id' => $this->firm->id,
            'user_id' => auth()->id(),
            'period' => $this->exportPeriod,
            'format' => $this->exportFormat,
            'scope' => $this->clientSelection,
            'client_ids' => $clientIds,
            'clients_count' => count($clientIds),
        ]);

        app(ExportService::class)->generate($exportHistory);

        unset($this->exportHistories);

        $this->modal('export-groupe')->close();

        $this->dispatch('toast', type: 'success', title: __('Export généré avec succès.'));

        $this->redirect(route('export.download', $exportHistory), navigate: false);
    }

    public function exportClient(string $companyId): void
    {
        $this->clientSelection = 'manual';
        $this->selectedClientIds = [$companyId];
        $this->exportPeriod = now()->format('Y-m');
        $this->exportFormat = 'excel';
        unset($this->exportInvoiceCount);
        unset($this->selectedClientsCount);

        $this->modal('export-groupe')->show();
    }

    // ─── Helpers ──────────────────────────────────────────────────────────

    public function exportPeriodLabel(): string
    {
        if (empty($this->exportPeriod)) {
            return '';
        }

        $period = collect($this->exportPeriods)->firstWhere('value', $this->exportPeriod);

        return $period['label'] ?? $this->exportPeriod;
    }

    public function currentPeriodLabel(): string
    {
        return format_month(now());
    }

    public function selectedClientsLabel(): string
    {
        $count = $this->selectedClientsCount;

        return $count.' '.($count > 1 ? 'clients sélectionnés' : 'client sélectionné');
    }

    /**
     * Identifiants des PME à exporter, toujours bornés au portefeuille actif
     * du cabinet : `selectedClientIds` vient du client et ne doit jamais
     * permettre d'exporter les factures d'une PME suivie par un autre cabinet.
     *
     * @return array<int, string>
     */
    private function resolveClientIds(): array
    {
        if (! $this->firm) {
            return [];
        }

        $portfolioIds = app(PortfolioService::class)->activeSmeIds($this->firm);

        if ($this->clientSelection === 'all') {
            return $portfolioIds->values()->all();
        }

        return $portfolioIds->intersect($this->selectedClientIds)->values()->all();
    }

    private function exportFilteredInvoices(): Collection
    {
        $clientIds = $this->resolveClientIds();

        if (empty($clientIds)) {
            return collect();
        }

        $query = Invoice::query()->whereIn('company_id', $clientIds);

        $period = $this->exportPeriod;
        $year = (int) substr($period, 0, 4);

        return match (true) {
            str_contains($period, '-T1') => $query->whereYear('issued_at', $year)->whereMonth('issued_at', '>=', 1)->whereMonth('issued_at', '<=', 3)->get(),
            str_contains($period, '-T2') => $query->whereYear('issued_at', $year)->whereMonth('issued_at', '>=', 4)->whereMonth('issued_at', '<=', 6)->get(),
            str_contains($period, '-T3') => $query->whereYear('issued_at', $year)->whereMonth('issued_at', '>=', 7)->whereMonth('issued_at', '<=', 9)->get(),
            str_contains($period, '-T4') => $query->whereYear('issued_at', $year)->whereMonth('issued_at', '>=', 10)->whereMonth('issued_at', '<=', 12)->get(),
            str_contains($period, '-S1') => $query->whereYear('issued_at', $year)->whereMonth('issued_at', '>=', 1)->whereMonth('issued_at', '<=', 6)->get(),
            str_contains($period, '-S2') => $query->whereYear('issued_at', $year)->whereMonth('issued_at', '>=', 7)->whereMonth('issued_at', '<=', 12)->get(),
            strlen($period) === 4        => $query->whereYear('issued_at', $year)->get(),
            default                      => $query->whereYear('issued_at', $year)->whereMonth('issued_at', (int) substr($period, 5, 2))->get(),
        };
    }

    /** @return array<int, array{code: string, label: string}> */
    public function planDeComptes(): array
    {
        return [
            ['code' => '710000', 'label' => 'Ventes de marchandises'],
            ['code' => '411000', 'label' => 'Clients'],
            ['code' => '445710', 'label' => 'TVA collectée'],
            ['code' => '601000', 'label' => 'Achats de marchandises'],
            ['code' => '445660', 'label' => 'TVA déductible'],
            ['code' => '401000', 'label' => 'Fournisseurs'],
        ];
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">

    {{-- ─── En-tête ──────────────────────────────────────────────────────── --}}
    <section class="app-shell-panel overflow-hidden">
        <div class="flex flex-col gap-4 p-6 lg:flex-row lg:items-start lg:justify-between">
            <div>
                <p class="text-sm font-semibold uppercase tracking-[0.24em] text-teal">{{ __('Comptabilité') }}</p>
                <h2 class="mt-2 text-3xl font-semibold tracking-tight text-ink">{{ __('Export groupé') }}</h2>
                <p class="mt-2 max-w-3xl text-sm text-slate-500">
                    {{ __('Exportez les écritures de plusieurs clients sur une période donnée, dans un format compatible avec votre logiciel comptable.') }}
                </p>
                <p class="mt-1 text-sm text-slate-500">
                    {{ $this->clients->count() }} {{ $this->clients->count() > 1 ? 'clients éligibles' : 'client éligible' }}
                    · {{ __('Période sélectionnée :') }} {{ $this->currentPeriodLabel() }}
                </p>
            </div>

            <div class="flex shrink-0 items-center gap-3">
                <button
                    type="button"
                    wire:click="mountExportModal"
                    class="inline-flex items-center gap-2 rounded-xl border border-primary/20 bg-primary px-5 py-2.5 text-sm font-semibold text-white shadow-[0_8px_24px_rgba(2,77,77,0.18)] transition hover:bg-primary/90"
                >
                    <x-app.icon name="export" class="size-4" />
                    {{ __('Lancer un export') }}
                </button>
            </div>
        </div>
    </section>


    {{-- ─── Historique des exports ─────────────────────────────────────── --}}
    <section class="app-shell-panel">
        <div class="px-6 pt-6 pb-4">
            <x-section-header
                :title="__('Historique des exports')"
                :subtitle="__('Retrouvez les derniers exports générés pour votre cabinet.')"
            />
        </div>

        @if ($this->exportHistories->isEmpty())
            <div class="px-6 pb-6">
                <p class="text-sm text-slate-500">{{ __('Aucun export réalisé pour le moment.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-t border-slate-100 text-sm font-semibold text-slate-500">
                            <th class="px-6 py-3">{{ __('Date') }}</th>
                            <th class="px-6 py-3">{{ __('Période') }}</th>
                            <th class="px-6 py-3">{{ __('Format') }}</th>
                            <th class="px-6 py-3">{{ __('Clients') }}</th>
                            <th class="px-6 py-3">{{ __('Lancé par') }}</th>
                            <th class="px-6 py-3">{{ __('Statut') }}</th>
                            <th class="px-6 py-3 text-right">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($this->exportHistories as $history)
                            <tr class="transition hover:bg-slate-50/50">
                                <td class="whitespace-nowrap px-6 py-3.5 font-medium text-ink">
                                    {{ format_date($history->created_at, true) }}
                                </td>
                                <td class="whitespace-nowrap px-6 py-3.5 text-slate-600">{{ $history->period }}</td>
                                <td class="whitespace-nowrap px-6 py-3.5">
                                    <span class="rounded-full bg-slate-100 px-2.5 py-1 text-sm font-semibold text-slate-600">
                                        {{ match($history->format) {
                                            ExportFormat::Sage100 => 'Sage 100',
                                            ExportFormat::Ebp => 'EBP',
                                            ExportFormat::Excel => 'Excel',
                                            default => $history->format->value ?? $history->format,
                                        } }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-6 py-3.5 text-slate-600">{{ $history->clients_count }}</td>
                                <td class="whitespace-nowrap px-6 py-3.5 text-slate-600">{{ $history->user?->full_name ?? '—' }}</td>
                                <td class="whitespace-nowrap px-6 py-3.5">
                                    <span class="inline-flex items-center rounded-full bg-emerald-50 px-2.5 py-1 text-sm font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                                        {{ __('Terminé') }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-6 py-3.5 text-right">
                                    @if ($history->file_path)
                                        <a
                                            href="{{ route('export.download', $history) }}"
                                            class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-ink shadow-sm transition hover:bg-slate-50"
                                        >
                                            <x-app.icon name="download" class="size-3.5" />
                                            {{ __('Télécharger') }}
                                        </a>
                                    @else
                                        <span class="text-sm text-slate-400">{{ __('Indisponible') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- ─── Export client individuel ───────────────────────────────────── --}}
    <section class="app-shell-panel">
        <div class="flex items-center justify-between px-6 pt-6 pb-4">
            <div>
                <h2 class="text-lg font-bold text-ink">{{ __('Export par client') }}</h2>
                <p class="mt-1 text-sm text-slate-500">{{ __('Exportez les écritures comptables d’un client spécifique.') }}</p>
            </div>

            <div class="relative">
                <input
                    type="text"
                    wire:model.live.debounce.300ms="searchClient"
                    placeholder="{{ __('Rechercher une entreprise...') }}"
                    class="w-64 rounded-xl border border-slate-200 bg-white px-4 py-2 pl-10 text-sm text-ink placeholder-slate-400 shadow-sm focus:border-primary focus:ring-1 focus:ring-primary focus:outline-none"
                />
                <svg class="absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-slate-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
            </div>
        </div>

        @if ($this->clients->isEmpty())
            <div class="px-6 pb-6">
                <p class="text-sm text-slate-500">{{ __('Aucun client trouvé.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-t border-slate-100 text-sm font-semibold text-slate-500">
                            <th class="px-6 py-3">{{ __('Client') }}</th>
                            <th class="px-6 py-3 text-right"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($this->clients as $client)
                            <tr class="transition hover:bg-slate-50/50">
                                <td class="px-6 py-3.5">
                                    <div class="flex items-center gap-3">
                                        <div class="flex size-9 items-center justify-center rounded-xl bg-mist text-sm font-bold text-primary">
                                            {{ mb_substr($client->name, 0, 2) }}
                                        </div>
                                        <div>
                                            <p class="font-medium text-ink">{{ $client->name }}</p>
                                            <p class="text-sm text-slate-500">
                                                {{ ucfirst($client->plan ?? 'Offre non définie') }} · {{ $this->currentPeriodLabel() }}
                                            </p>
                                        </div>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-6 py-3.5 text-right">
                                    <button
                                        type="button"
                                        wire:click="exportClient('{{ $client->id }}')"
                                        class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-ink shadow-sm transition hover:bg-slate-50"
                                    >
                                        <x-app.icon name="export" class="size-3.5" />
                                        {{ __('Exporter') }}
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- ─── Plan de comptes (Sage 100) ─────────────────────────────────── --}}
    <section class="app-shell-panel">
        <div class="px-6 pt-6 pb-4">
            <x-section-header
                :title="__('Plan de comptes (Sage 100)')"
                :subtitle="__('Comptes utilisés pour générer les écritures du fichier exporté.')"
            />
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-t border-slate-100 text-sm font-semibold text-slate-500">
                        <th class="px-6 py-3">{{ __('Code') }}</th>
                        <th class="px-6 py-3">{{ __('Libellé') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($this->planDeComptes() as $account)
                        <tr class="transition hover:bg-slate-50/50">
                            <td class="whitespace-nowrap px-6 py-3.5">
                                <span class="rounded-md bg-slate-100 px-2 py-0.5 font-mono text-sm font-semibold text-slate-700">
                                    {{ $account['code'] }}
                                </span>
                            </td>
                            <td class="px-6 py-3.5 font-medium text-ink">{{ $account['label'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    {{-- ─── Modale Export Groupé ───────────────────────────────────────── --}}
    <flux:modal name="export-groupe" variant="bare" class="!bg-transparent !p-0 !shadow-none !ring-0">
        <div class="w-[540px] max-w-[540px] rounded-[2rem] bg-white p-8">

            <div class="flex items-start justify-between">
                <div>
                    <h3 class="text-xl font-bold text-ink">{{ __('Export groupé') }}</h3>
                    <p class="mt-1 text-sm text-slate-500">{{ __('Paramètres de l\'export comptable') }}</p>
                </div>
                <flux:modal.close>
                    <button type="button" class="rounded-full border border-slate-200 p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-700">
                        <flux:icon name="x-mark" class="size-5" />
                    </button>
                </flux:modal.close>
            </div>

            {{-- Période --}}
            <div class="mt-6">
                <label class="text-sm font-medium text-slate-700">{{ __('Période') }}</label>
                <x-select-native>
                    <select
                        wire:model.live="exportPeriod"
                        class="col-start-1 row-start-1 appearance-none mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-4 py-3 pr-8 text-sm font-medium text-ink shadow-sm focus:border-primary focus:ring-1 focus:ring-primary focus:outline-none"
                    >
                        @foreach (['Mois', 'Trimestre', 'Semestre', 'Année'] as $groupType)
                            @php $grouped = collect($this->exportPeriods)->where('type', $groupType); @endphp
                            @if ($grouped->isNotEmpty())
                                <optgroup label="{{ $groupType }}">
                                    @foreach ($grouped as $period)
                                        <option value="{{ $period['value'] }}">{{ $period['label'] }}</option>
                                    @endforeach
                                </optgroup>
                            @endif
                        @endforeach
                    </select>
                </x-select-native>
            </div>

            {{-- Format --}}
            <div class="mt-5">
                <label class="text-sm/6 font-medium text-slate-700">{{ __('Format') }}</label>
                <div class="mt-3 flex items-center space-x-10">
                    @foreach ([
                        'excel'  => 'Excel',
                        'sage100' => 'Sage 100',
                        'ebp'    => 'EBP',
                    ] as $value => $label)
                        <div class="flex items-center">
                            <input
                                id="export-format-{{ $value }}"
                                type="radio"
                                wire:model="exportFormat"
                                value="{{ $value }}"
                                class="relative size-4 appearance-none rounded-full border border-slate-300 bg-white before:absolute before:inset-1 before:rounded-full before:bg-white checked:border-primary checked:bg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary not-checked:before:hidden forced-colors:appearance-auto forced-colors:before:hidden"
                            />
                            <label for="export-format-{{ $value }}" class="ml-3 block cursor-pointer text-sm/6 font-medium text-ink">
                                {{ $label }}
                            </label>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Clients inclus --}}
            <div class="mt-5">
                <label class="text-sm/6 font-medium text-slate-700">{{ __('Périmètre clients') }}</label>
                <div class="mt-3 flex items-center space-x-10">
                    @foreach ([
                        'all'    => __('Tous les clients éligibles'),
                        'manual' => __('Sélection manuelle'),
                    ] as $value => $label)
                        <div class="flex items-center">
                            <input
                                id="client-selection-{{ $value }}"
                                type="radio"
                                wire:model.live="clientSelection"
                                value="{{ $value }}"
                                class="relative size-4 appearance-none rounded-full border border-slate-300 bg-white before:absolute before:inset-1 before:rounded-full before:bg-white checked:border-primary checked:bg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary not-checked:before:hidden forced-colors:appearance-auto forced-colors:before:hidden"
                            />
                            <label for="client-selection-{{ $value }}" class="ml-3 block cursor-pointer text-sm/6 font-medium text-ink">
                                {{ $label }}
                            </label>
                        </div>
                    @endforeach
                </div>

                {{-- Client checkboxes --}}
                @if ($clientSelection === 'manual')
                    <div class="mt-3">
                        <div class="mb-2 flex items-center justify-between">
                            <span class="text-sm text-slate-500">
                                {{ $this->selectedClientsLabel() }}
                            </span>
                            <button
                                type="button"
                                wire:click="toggleAllClients"
                                class="text-sm font-medium text-primary hover:underline"
                            >
                                {{ count($selectedClientIds) === $this->clients->count() ? __('Tout désélectionner') : __('Tout sélectionner') }}
                            </button>
                        </div>
                        <div class="max-h-48 overflow-y-auto rounded-xl border border-slate-200">
                            @foreach ($this->clients as $client)
                                <label
                                    for="client-{{ $client->id }}"
                                    class="relative flex cursor-pointer items-center gap-3 px-3 py-2.5 transition select-none hover:bg-slate-50"
                                >
                                    <div class="flex h-6 shrink-0 items-center">
                                        <div class="group grid size-4 grid-cols-1">
                                            <input
                                                id="client-{{ $client->id }}"
                                                type="checkbox"
                                                wire:click="toggleClient('{{ $client->id }}')"
                                                @checked(in_array($client->id, $selectedClientIds))
                                                class="col-start-1 row-start-1 appearance-none rounded-sm border border-slate-300 bg-white checked:border-primary checked:bg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:border-slate-300 disabled:bg-slate-100 disabled:checked:bg-slate-100 forced-colors:appearance-auto"
                                            />
                                            <svg viewBox="0 0 14 14" fill="none" class="pointer-events-none col-start-1 row-start-1 size-3.5 self-center justify-self-center stroke-white group-has-disabled:stroke-slate-950/25">
                                                <path d="M3 8L6 11L11 3.5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="opacity-0 group-has-checked:opacity-100" />
                                            </svg>
                                        </div>
                                    </div>
                                    <span class="text-sm/6 font-medium text-ink">{{ $client->name }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            {{-- Résumé --}}
            @if ($exportPeriod)
                <div class="mt-6 rounded-xl bg-slate-50 px-5 py-3 text-sm font-medium text-slate-600">
                    {{ $this->exportInvoiceCount }} {{ $this->exportInvoiceCount > 1 ? 'factures' : 'facture' }}
                    · {{ $this->exportPeriodLabel() }}
                    · {{ ['sage100' => 'Sage 100', 'ebp' => 'EBP', 'excel' => 'Excel'][$exportFormat] ?? $exportFormat }}
                    · {{ $this->selectedClientsCount }} {{ $this->selectedClientsCount > 1 ? 'clients' : 'client' }}
                </div>
            @endif

            {{-- Action --}}
            <div class="mt-6">
                <button
                    type="button"
                    wire:click="generateExport"
                    @class([
                        'w-full rounded-2xl py-3.5 text-base font-semibold transition',
                        'bg-primary text-white shadow-sm hover:bg-primary/90' => $this->exportInvoiceCount > 0,
                        'cursor-not-allowed bg-slate-100 text-slate-500' => $this->exportInvoiceCount === 0,
                    ])
                    @if ($this->exportInvoiceCount === 0) disabled @endif
                >
                    {{ __('Générer et télécharger') }}
                </button>
            </div>
        </div>
    </flux:modal>

</div>
