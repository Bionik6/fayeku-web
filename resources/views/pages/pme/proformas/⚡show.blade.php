<?php

use App\Support\SafeUploadExtension;
use App\Enums\PME\ProposalDocumentStatus;
use App\Models\Auth\Company;
use App\Models\PME\ProposalDocument;
use App\Services\PME\DocumentLifecycleService;
use App\Services\PME\ProposalDocumentService;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Proforma')] #[Layout('layouts::pme')] class extends Component {
    use WithFileUploads;

    public ProposalDocument $proforma;

    public ?Company $company = null;

    public ?string $confirmConvert = null;

    public ?string $confirmDelete = null;

    // Modal "Enregistrer un bon de commande"
    public bool $showPoModal = false;

    public string $poReference = '';

    public string $poReceivedAt = '';

    public string $poNotes = '';

    /** Upload optionnel d'un PDF de bon de commande. */
    public $poFile = null;

    public bool $removePoFile = false;

    // Modal "Annuler la proforma"
    public bool $showCancelModal = false;

    public string $cancelReason = '';

    // Modal "Marquer comme acceptée" (avec choix informel / BC)
    public bool $showAcceptModal = false;

    /** 'informal' | 'po' */
    public string $acceptMode = 'informal';

    public string $acceptanceNote = '';

    // Modal "Marquer comme refusée"
    public bool $showDeclineModal = false;

    public string $declineReason = '';

    // Modal "Prolonger la validité"
    public bool $showExtendValidityModal = false;

    public ?string $newValidUntil = null;

    // Modal "Envoyer la proforma"
    public bool $showSendModal = false;

    /** 'whatsapp' | 'email' */
    public string $sendChannel = 'whatsapp';

    public string $sendRecipient = '';

    public string $sendMessage = '';

    /** Code pays ISO-2 pour le composant phone-input (WhatsApp). */
    public string $sendCountry = 'SN';

    /** @var array<string, string> Liste des pays disponibles pour le composant phone-input. */
    public array $sendPhoneCountries = [];

    public function mount(ProposalDocument $proforma): void
    {
        $this->company = auth()->user()->smeCompany();

        abort_unless(
            $this->company && $proforma->company_id === $this->company->id && $proforma->isProforma(),
            404
        );

        $proforma->load(['client', 'lines', 'invoice']);

        $this->proforma = $proforma;

        // Liste des pays pour le sélecteur du composant phone-input.
        $this->sendPhoneCountries = collect(config('fayeku.phone_countries', []))
            ->map(fn ($c) => $c['label'])
            ->all();

        // Auto-ouvre la modale d'envoi quand on arrive depuis le formulaire
        // de création/édition (`?send=1`) — flow "Créer et envoyer la proforma".
        if (request()->boolean('send')) {
            $this->openSendModal();
        }
    }

    #[Computed]
    public function statusDisplay(): array
    {
        $isExpired = $this->proforma->status === ProposalDocumentStatus::Expired
            || ($this->proforma->valid_until && $this->proforma->valid_until->isPast() && $this->proforma->status === ProposalDocumentStatus::Sent);

        return match (true) {
            $this->proforma->invoice !== null,
            $this->proforma->status === ProposalDocumentStatus::Converted => ['label' => 'Facturée', 'class' => 'bg-teal-50 text-teal-700 ring-1 ring-inset ring-teal-600/20'],
            $isExpired => ['label' => 'Expirée', 'class' => 'bg-slate-100 text-slate-500 ring-1 ring-inset ring-slate-500/20'],
            $this->proforma->status === ProposalDocumentStatus::Accepted => ['label' => 'Acceptée', 'class' => 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20'],
            $this->proforma->status === ProposalDocumentStatus::PoReceived => ['label' => 'Bon de Commande reçu', 'class' => 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20'],
            $this->proforma->status === ProposalDocumentStatus::Sent => ['label' => 'Envoyée', 'class' => 'bg-blue-50 text-blue-700 ring-1 ring-inset ring-blue-600/20'],
            $this->proforma->status === ProposalDocumentStatus::Draft => ['label' => 'Brouillon', 'class' => 'bg-slate-100 text-slate-600 ring-1 ring-inset ring-slate-600/20'],
            $this->proforma->status === ProposalDocumentStatus::Declined => ['label' => 'Refusée', 'class' => 'bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/20'],
            $this->proforma->status === ProposalDocumentStatus::Cancelled => ['label' => 'Annulée', 'class' => 'bg-slate-100 text-slate-600 ring-1 ring-inset ring-slate-600/20'],
            default => ['label' => ucfirst($this->proforma->status->value), 'class' => 'bg-slate-100 text-slate-600 ring-1 ring-inset ring-slate-600/20'],
        };
    }

    #[Computed]
    public function validityLabel(): ?string
    {
        if (! $this->proforma->valid_until) {
            return null;
        }

        if (in_array($this->proforma->status, [ProposalDocumentStatus::Converted, ProposalDocumentStatus::PoReceived], true) || $this->proforma->invoice) {
            return null;
        }

        $days = (int) now()->startOfDay()->diffInDays($this->proforma->valid_until->copy()->startOfDay(), false);

        if ($days < 0) {
            $abs = abs($days);

            return $abs > 1
                ? __('Expirée depuis :days jours', ['days' => $abs])
                : __('Expirée depuis :days jour', ['days' => $abs]);
        }

        if ($days === 0) {
            return __("Expire aujourd'hui");
        }

        return $days > 1
            ? __('Dans :days jours', ['days' => $days])
            : __('Dans :days jour', ['days' => $days]);
    }

    #[Computed]
    public function isEditable(): bool
    {
        return in_array($this->proforma->status, [ProposalDocumentStatus::Draft, ProposalDocumentStatus::Sent], true);
    }

    #[Computed]
    public function lifecycleState(): array
    {
        return app(DocumentLifecycleService::class)->forProforma($this->proforma);
    }

    // ─── Bon de commande ─────────────────────────────────────────────────────

    public function openPoModal(): void
    {
        // Le BC peut être renseigné sur une proforma Envoyée ou Acceptée.
        if (! in_array($this->proforma->status, [ProposalDocumentStatus::Sent, ProposalDocumentStatus::Accepted, ProposalDocumentStatus::PoReceived], true)) {
            return;
        }
        $this->resetErrorBag();
        $this->poReference = $this->proforma->po_reference ?? '';
        $this->poReceivedAt = $this->proforma->po_received_at?->format('Y-m-d') ?? now()->format('Y-m-d');
        $this->poNotes = $this->proforma->po_notes ?? '';
        $this->acceptanceNote = $this->proforma->acceptance_note ?? '';
        $this->acceptMode = $this->proforma->has_no_formal_po ? 'informal' : 'po';
        $this->poFile = null;
        $this->removePoFile = false;
        $this->showPoModal = true;
    }

    public function closePoModal(): void
    {
        $this->showPoModal = false;
        $this->resetErrorBag();
    }

    public function recordPurchaseOrder(): void
    {
        $rules = $this->acceptMode === 'informal'
            ? [
                'acceptanceNote' => ['nullable', 'string', 'max:1000'],
            ]
            : [
                'poReference' => ['required', 'string', 'max:100'],
                'poReceivedAt' => ['required', 'date'],
                'poNotes' => ['nullable', 'string', 'max:1000'],
                'poFile' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            ];

        $this->validate($rules, [
            'poReference.required' => __('La référence du bon de commande est requise.'),
            'poReceivedAt.required' => __('La date du bon de commande est requise.'),
            'poFile.mimes' => __('Le fichier doit être un PDF ou une image (JPG/PNG).'),
            'poFile.max' => __('Le fichier ne doit pas dépasser 5 Mo.'),
        ]);

        if (! in_array($this->proforma->status, [ProposalDocumentStatus::Sent, ProposalDocumentStatus::Accepted, ProposalDocumentStatus::PoReceived], true)) {
            $this->showPoModal = false;

            return;
        }

        if ($this->acceptMode === 'informal') {
            // Switch (back) to informal acceptance: clear all BC fields, revert
            // status to Accepted, save the optional note.
            if ($this->proforma->po_file_path && Storage::exists($this->proforma->po_file_path)) {
                Storage::delete($this->proforma->po_file_path);
            }
            $this->proforma->update([
                'status' => ProposalDocumentStatus::Accepted,
                'has_no_formal_po' => true,
                'po_reference' => null,
                'po_received_at' => null,
                'po_file_path' => null,
                'po_notes' => null,
            ]);
            app(ProposalDocumentService::class)->markAsAccepted($this->proforma, $this->acceptanceNote);
        } else {
            $filePath = $this->resolvePoFilePath();
            $this->proforma->update(['has_no_formal_po' => false, 'po_file_path' => $filePath]);
            app(ProposalDocumentService::class)->markAsPoReceived($this->proforma, [
                'reference' => trim($this->poReference),
                'received_at' => $this->poReceivedAt,
                'notes' => trim($this->poNotes) ?: null,
            ]);
        }

        $this->proforma->refresh();
        $this->poFile = null;
        $this->removePoFile = false;
        $this->showPoModal = false;
        unset($this->statusDisplay, $this->validityLabel, $this->isEditable, $this->lifecycleState);
        $this->dispatch('toast', type: 'success', title: __('Bon de commande enregistré.'));
    }

    /**
     * Stocke un nouveau PDF, supprime l'ancien si remplacé/supprimé, ou
     * conserve le path actuel si aucune action sur le fichier.
     */
    private function resolvePoFilePath(): ?string
    {
        $current = $this->proforma->po_file_path;

        if ($this->poFile) {
            if ($current && Storage::exists($current)) {
                Storage::delete($current);
            }

            $ext = SafeUploadExtension::for($this->poFile, fallback: 'pdf');
            $filename = 'bc-'.now()->format('YmdHis').'.'.$ext;
            $path = "pme/proformas/{$this->proforma->id}/bc/{$filename}";
            Storage::put($path, file_get_contents($this->poFile->getRealPath()));

            return $path;
        }

        if ($this->removePoFile && $current) {
            if (Storage::exists($current)) {
                Storage::delete($current);
            }

            return null;
        }

        return $current;
    }

    public function downloadPoFile()
    {
        abort_unless($this->proforma->po_file_path && Storage::exists($this->proforma->po_file_path), 404);

        $ext = pathinfo($this->proforma->po_file_path, PATHINFO_EXTENSION) ?: 'pdf';
        $name = ($this->proforma->po_reference ?: 'bon-de-commande').'.'.$ext;

        return Storage::download($this->proforma->po_file_path, $name);
    }

    /**
     * Conserve l'action rapide depuis la liste unifiée (clic dans le dropdown
     * sans passer par la modale BC). Statut seul, sans détails.
     */
    public function markAsPoReceived(): void
    {
        if ($this->proforma->status !== ProposalDocumentStatus::Sent) {
            return;
        }
        app(ProposalDocumentService::class)->markAsPoReceived($this->proforma);
        $this->proforma->refresh();
        unset($this->statusDisplay, $this->validityLabel, $this->isEditable, $this->lifecycleState);
        $this->dispatch('toast', type: 'success', title: __('Bon de commande reçu : la proforma peut être convertie en facture.'));
    }

    // ─── Envoi (WhatsApp / Email) ────────────────────────────────────────────

    public function openSendModal(): void
    {
        if ($this->proforma->status === ProposalDocumentStatus::Converted) {
            return;
        }

        $this->resetErrorBag();
        $client = $this->proforma->client;

        // Canal par défaut : WhatsApp si téléphone dispo, sinon email.
        $this->sendChannel = filled($client?->phone) ? 'whatsapp' : 'email';
        $this->fillSendDefaults();
        $this->showSendModal = true;
    }

    public function closeSendModal(): void
    {
        $this->showSendModal = false;
        $this->resetErrorBag();
    }

    public function updatedSendChannel(): void
    {
        $this->fillSendDefaults();
    }

    private function fillSendDefaults(): void
    {
        $client = $this->proforma->client;

        if ($this->sendChannel === 'email') {
            $this->sendRecipient = $client?->email ?? '';
        } else {
            $clientPhone = $client?->phone ?? '';
            // Détection du pays + extraction du numéro local depuis le format international.
            // PhoneNumber::parse couvre toute l'Afrique de l'Ouest (config `phone_countries`),
            // contrairement à AuthService qui se limite à SN/CI.
            if (filled($clientPhone)) {
                $parsed = PhoneNumber::parse($clientPhone);
                $this->sendCountry = $parsed['country_code'];
                $this->sendRecipient = $parsed['local_number'];
            } else {
                $this->sendCountry = $this->company?->country_code ?? 'SN';
                $this->sendRecipient = '';
            }
        }
        $this->sendMessage = $this->buildSendMessage();
    }

    private function buildSendMessage(): string
    {
        $link = route('pme.proformas.pdf', $this->proforma->public_code);
        $total = format_money($this->proforma->total, $this->proforma->currency);
        $validUntil = $this->proforma->valid_until ? format_date($this->proforma->valid_until) : '—';
        $reference = $this->proforma->reference;
        $signature = $this->buildSignature();

        return <<<MSG
            Bonjour,

            Suite à nos échanges, veuillez trouver notre facture proforma n° *{$reference}*, d'un montant de *{$total}*.

            Consulter la proforma :
            {$link}

            Cette proforma est valable jusqu'au *{$validUntil}* et peut servir à la validation de votre commande.

            {$signature}
            MSG;
    }

    private function buildSignature(): string
    {
        $sender = trim((string) ($this->company?->sender_name ?? ''));
        $companyName = trim((string) ($this->company?->name ?? ''));

        $lines = ['Cordialement,'];
        if ($sender !== '') {
            $lines[] = $sender;
        }
        if ($companyName !== '') {
            $lines[] = $companyName;
        }

        return implode("\n", $lines);
    }

    #[Computed]
    public function sendOpenUrl(): string
    {
        if ($this->sendChannel === 'whatsapp') {
            // Garantit le préfixe pays correct quelle que soit la saisie (local ou international).
            $digits = PhoneNumber::digitsForWhatsApp($this->sendRecipient, $this->sendCountry);

            return 'https://wa.me/'.$digits.'?text='.rawurlencode($this->sendMessage);
        }

        $subject = rawurlencode((string) __('Facture Proforma :ref', ['ref' => $this->proforma->reference]));

        return 'mailto:'.$this->sendRecipient.'?subject='.$subject.'&body='.rawurlencode($this->sendMessage);
    }

    public function confirmSend(): void
    {
        $rules = $this->sendChannel === 'email'
            ? ['sendRecipient' => ['required', 'email']]
            : ['sendRecipient' => ['required', 'string', 'min:6']];

        $this->validate($rules + [
            'sendMessage' => ['required', 'string', 'min:5'],
        ], [
            'sendRecipient.required' => __('Renseignez un destinataire.'),
            'sendRecipient.email' => __("L'adresse email n'est pas valide."),
            'sendMessage.required' => __('Le message ne peut pas être vide.'),
        ]);

        // Le clic sur "Envoyer depuis WhatsApp/messagerie" déclenche la transition
        // Draft → Sent : l'utilisateur a validé l'envoi, on bascule la fiche.
        $statusChanged = false;
        if ($this->proforma->status === ProposalDocumentStatus::Draft) {
            app(ProposalDocumentService::class)->markAsSent($this->proforma);
            $this->proforma->refresh();
            unset($this->statusDisplay, $this->validityLabel, $this->isEditable, $this->lifecycleState);
            $statusChanged = true;
        }

        // L'ouverture du canal externe (WhatsApp / mailto) se fait côté client
        // dans le click-handler de la modale (cf. send-modal.blade.php) pour ne
        // pas déclencher le popup-blocker.
        $this->showSendModal = false;

        if ($statusChanged) {
            $this->dispatch('toast', type: 'success', title: __('Proforma marquée comme envoyée.'));
        }
    }

    public function openDeclineModal(): void
    {
        if ($this->proforma->status !== ProposalDocumentStatus::Sent) {
            return;
        }
        $this->declineReason = '';
        $this->resetErrorBag();
        $this->showDeclineModal = true;
    }

    public function closeDeclineModal(): void
    {
        $this->showDeclineModal = false;
    }

    public function confirmDecline(): void
    {
        if ($this->proforma->status !== ProposalDocumentStatus::Sent) {
            $this->showDeclineModal = false;

            return;
        }
        app(ProposalDocumentService::class)->markAsDeclined($this->proforma, $this->declineReason);
        $this->proforma->refresh();
        $this->showDeclineModal = false;
        unset($this->statusDisplay, $this->validityLabel, $this->isEditable, $this->lifecycleState);
        $this->dispatch('toast', type: 'success', title: __('La proforma a été marquée comme refusée.'));
    }

    public function requestConvert(): void
    {
        $this->confirmConvert = $this->proforma->id;
    }

    public function cancelConvert(): void
    {
        $this->confirmConvert = null;
    }

    public function convertToInvoice(?string $id = null): void
    {
        abort_unless($this->company, 403);
        $this->confirmConvert = null;

        try {
            $invoice = app(ProposalDocumentService::class)->convertToInvoice($this->proforma, $this->company);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->dispatch('toast', type: 'error', title: $e->getMessage());

            return;
        }

        $this->redirect(route('pme.invoices.edit', $invoice), navigate: true);
    }

    public function requestDelete(): void
    {
        $this->confirmDelete = $this->proforma->id;
    }

    public function cancelDelete(): void
    {
        $this->confirmDelete = null;
    }

    public function deleteProforma(?string $id = null): void
    {
        $this->confirmDelete = null;
        if ($this->proforma->status !== ProposalDocumentStatus::Draft) {
            return;
        }
        $this->proforma->delete();
        session()->flash('success', __('La proforma a été supprimée.'));
        $this->redirect(route('pme.quotes.index'), navigate: true);
    }

    public function openAcceptModal(): void
    {
        if ($this->proforma->status !== ProposalDocumentStatus::Sent) {
            return;
        }
        $this->acceptMode = 'informal';
        $this->acceptanceNote = '';
        $this->poReference = '';
        $this->poReceivedAt = now()->format('Y-m-d');
        $this->poNotes = '';
        $this->poFile = null;
        $this->removePoFile = false;
        $this->resetErrorBag();
        $this->showAcceptModal = true;
    }

    public function closeAcceptModal(): void
    {
        $this->showAcceptModal = false;
        $this->resetErrorBag();
    }

    public function confirmAccept(): void
    {
        if ($this->proforma->status !== ProposalDocumentStatus::Sent) {
            $this->showAcceptModal = false;

            return;
        }

        if ($this->acceptMode === 'po') {
            $this->validate([
                'poReference' => ['required', 'string', 'max:100'],
                'poReceivedAt' => ['required', 'date'],
                'poNotes' => ['nullable', 'string', 'max:1000'],
                'poFile' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            ], [
                'poReference.required' => __('La référence du bon de commande est requise.'),
                'poReceivedAt.required' => __('La date de réception du BC est requise.'),
                'poFile.mimes' => __('Le fichier doit être un PDF ou une image (JPG/PNG).'),
                'poFile.max' => __('Le fichier ne doit pas dépasser 5 Mo.'),
            ]);

            $filePath = $this->resolvePoFilePath();

            $this->proforma->update([
                'has_no_formal_po' => false,
                'po_file_path' => $filePath,
            ]);
            app(ProposalDocumentService::class)->markAsAccepted($this->proforma);
            app(ProposalDocumentService::class)->markAsPoReceived($this->proforma, [
                'reference' => trim($this->poReference),
                'received_at' => $this->poReceivedAt,
                'notes' => trim($this->poNotes) ?: null,
            ]);
        } else {
            $this->validate([
                'acceptanceNote' => ['nullable', 'string', 'max:1000'],
            ]);

            $this->proforma->update(['has_no_formal_po' => true]);
            app(ProposalDocumentService::class)->markAsAccepted($this->proforma, $this->acceptanceNote);
        }

        $this->proforma->refresh();
        $this->showAcceptModal = false;
        $this->poFile = null;
        unset($this->statusDisplay, $this->validityLabel, $this->isEditable, $this->lifecycleState);
        $this->dispatch('toast', type: 'success', title: __('La proforma a été marquée comme acceptée.'));
    }

    // ─── Annulation ──────────────────────────────────────────────────────────

    public function openCancelModal(): void
    {
        $this->cancelReason = '';
        $this->resetErrorBag();
        $this->showCancelModal = true;
    }

    public function closeCancelModal(): void
    {
        $this->showCancelModal = false;
        $this->resetErrorBag();
    }

    public function confirmCancel(): void
    {
        $this->validate(['cancelReason' => ['required', 'string', 'min:3']]);

        try {
            app(ProposalDocumentService::class)->markAsCancelled($this->proforma, $this->cancelReason);
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', title: $e->getMessage());

            return;
        }

        $this->proforma->refresh();
        $this->showCancelModal = false;
        unset($this->statusDisplay, $this->validityLabel, $this->isEditable, $this->lifecycleState);
        $this->dispatch('toast', type: 'success', title: __('La proforma a été annulée.'));
    }

    // ─── Prolongation de validité ────────────────────────────────────────────

    public function openExtendValidityModal(): void
    {
        $this->newValidUntil = ($this->proforma->valid_until ?? now())
            ->copy()->addDays(30)->toDateString();
        $this->resetErrorBag();
        $this->showExtendValidityModal = true;
    }

    public function closeExtendValidityModal(): void
    {
        $this->showExtendValidityModal = false;
        $this->resetErrorBag();
    }

    public function confirmExtendValidity(): void
    {
        $this->validate(['newValidUntil' => ['required', 'date', 'after:today']]);

        try {
            app(ProposalDocumentService::class)->extendValidity($this->proforma, Carbon::parse($this->newValidUntil));
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', title: $e->getMessage());

            return;
        }

        $this->proforma->refresh();
        $this->showExtendValidityModal = false;
        unset($this->statusDisplay, $this->validityLabel, $this->isEditable, $this->lifecycleState);
        $this->dispatch('toast', type: 'success', title: __('Validité prolongée.'));
    }

    public function duplicate(): void
    {
        abort_unless($this->company, 403);
        $copy = app(ProposalDocumentService::class)->duplicate($this->proforma, $this->company);
        $this->redirect(route('pme.proformas.edit', $copy), navigate: true);
    }

    public function archive(): void
    {
        try {
            app(ProposalDocumentService::class)->archive($this->proforma);
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', title: $e->getMessage());

            return;
        }

        session()->flash('success', __('La proforma a été archivée.'));
        $this->redirect(route('pme.quotes.index'), navigate: true);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    @php
        $p = $this->proforma;
        $status = $this->statusDisplay;
    @endphp

    {{-- En-tête --}}
    <section class="app-shell-panel overflow-hidden">
        <div class="flex flex-col gap-5 p-6 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <a href="{{ route('pme.quotes.index') }}" wire:navigate class="text-sm font-semibold text-slate-500 transition hover:text-primary">
                    {{ __('← Retour aux devis & proformas') }}
                </a>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <h2 class="text-3xl font-semibold tracking-tight text-ink">{{ $p->reference ?? '—' }}</h2>
                    <span class="inline-flex whitespace-nowrap items-center rounded-full px-3 py-1 text-sm font-semibold {{ $status['class'] }}">
                        {{ __($status['label']) }}
                    </span>
                </div>
                <p class="mt-2 text-sm text-slate-500">
                    @if ($p->client)
                        <a href="{{ route('pme.clients.show', $p->client_id) }}" wire:navigate class="font-medium text-ink hover:text-primary">{{ $p->client->name }}</a>
                        ·
                    @endif
                    {{ __('Émise le') }} {{ $p->issued_at ? format_date($p->issued_at) : '—' }}
                    @if ($p->valid_until)
                        · {{ __('valide jusqu\'au') }} {{ format_date($p->valid_until) }}
                        @if ($this->validityLabel)
                            <span class="ml-1 font-medium text-slate-500">({{ $this->validityLabel }})</span>
                        @endif
                    @endif
                </p>
            </div>
        </div>
    </section>

    {{-- KPIs --}}
    <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <article class="app-shell-stat-card">
            <p class="text-sm font-semibold uppercase tracking-[0.2em] text-teal">{{ __('Type') }}</p>
            <p class="mt-2 text-2xl font-semibold tracking-tight text-ink">{{ __('Proforma') }}</p>
            <p class="mt-1 text-sm text-slate-500">{{ __('Préfacture pour obtenir un bon de commande') }}</p>
        </article>

        <article class="app-shell-stat-card">
            <p class="text-sm font-semibold uppercase tracking-[0.2em] text-teal">{{ __('Montant TTC') }}</p>
            <p class="mt-2 text-3xl font-semibold tracking-tight text-ink">{{ format_money($p->total, $p->currency) }}</p>
            <p class="mt-1 text-sm text-slate-500">{{ __('HT :ht · TVA :tva', ['ht' => format_money($p->subtotal, $p->currency), 'tva' => format_money($p->tax_amount, $p->currency)]) }}</p>
        </article>

        <article class="app-shell-stat-card">
            <p class="text-sm font-semibold uppercase tracking-[0.2em] text-teal">{{ __('Validité') }}</p>
            @if ($p->valid_until)
                <p class="mt-2 text-2xl font-semibold tracking-tight text-ink">{{ format_date($p->valid_until) }}</p>
                <p class="mt-1 text-sm text-slate-500">{{ $this->validityLabel ?? '—' }}</p>
            @else
                <p class="mt-2 text-2xl font-semibold tracking-tight text-slate-400">—</p>
                <p class="mt-1 text-sm text-slate-500">{{ __('Aucune date de validité') }}</p>
            @endif
        </article>

        <article class="app-shell-stat-card">
            <p class="text-sm font-semibold uppercase tracking-[0.2em] text-teal">{{ __('Bon de commande') }}</p>
            @if ($p->invoice)
                <p class="mt-2 text-2xl font-semibold tracking-tight text-emerald-600">{{ __('Facturée') }}</p>
                <a href="{{ route('pme.invoices.show', $p->invoice) }}" wire:navigate class="mt-1 inline-flex items-center gap-1 text-sm font-semibold text-primary hover:text-primary-strong">
                    {{ $p->invoice->reference }} <flux:icon name="arrow-right" class="size-3.5" />
                </a>
            @elseif ($p->status === ProposalDocumentStatus::PoReceived)
                @if ($p->po_reference)
                    <p class="mt-2 truncate text-2xl font-semibold tracking-tight text-emerald-600">{{ $p->po_reference }}</p>
                    <p class="mt-1 text-sm text-slate-500">
                        {{ __('Reçu le') }} {{ $p->po_received_at ? format_date($p->po_received_at) : '—' }}
                    </p>
                @else
                    <p class="mt-2 text-2xl font-semibold tracking-tight text-emerald-600">{{ __('Bon de Commande reçu') }}</p>
                    <p class="mt-1 text-sm text-slate-500">{{ __('Prête à convertir en facture') }}</p>
                @endif
            @elseif ($p->status === ProposalDocumentStatus::Sent)
                <p class="mt-2 text-2xl font-semibold tracking-tight text-amber-500">{{ __('En attente') }}</p>
                <p class="mt-1 text-sm text-slate-500">{{ __('Pas encore de bon de commande') }}</p>
            @else
                <p class="mt-2 text-2xl font-semibold tracking-tight text-slate-400">—</p>
                <p class="mt-1 text-sm text-slate-500">{{ __('Non applicable') }}</p>
            @endif
        </article>
    </section>

    <x-documents.lifecycle-card :lifecycle="$this->lifecycleState" />

    {{-- Corps 2 colonnes : Aperçu en premier (full width sur mobile, 2/3 sur lg+),
         sidebar Client+Actions en 2e (full width sur mobile, 1/3 sur lg+). --}}
    <section class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {{-- Colonne gauche : Conditions / Aperçu / Activity --}}
        <div class="flex flex-col gap-6 lg:col-span-2">

            {{-- Conditions (uniquement si renseignées) --}}
            @if ($p->dossier_reference || $p->payment_terms || $p->delivery_terms)
                <article class="app-shell-panel p-6">
                    <h3 class="text-sm font-semibold uppercase tracking-[0.16em] text-slate-700">{{ __('Conditions') }}</h3>
                    <p class="mt-1 text-sm text-slate-500">{{ __('Informations attendues par les acheteurs publics et grands comptes.') }}</p>
                    <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        @if ($p->dossier_reference)
                            <div class="rounded-xl border border-slate-100 bg-slate-50/60 px-4 py-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Référence dossier') }}</p>
                                <p class="mt-1 text-sm font-medium text-ink">{{ $p->dossier_reference }}</p>
                            </div>
                        @endif
                        @if ($p->payment_terms)
                            <div class="rounded-xl border border-slate-100 bg-slate-50/60 px-4 py-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Conditions de paiement') }}</p>
                                <p class="mt-1 text-sm font-medium text-ink">{{ $p->payment_terms }}</p>
                            </div>
                        @endif
                        @if ($p->delivery_terms)
                            <div class="rounded-xl border border-slate-100 bg-slate-50/60 px-4 py-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Délai d\'exécution') }}</p>
                                <p class="mt-1 text-sm font-medium text-ink">{{ $p->delivery_terms }}</p>
                            </div>
                        @endif
                    </div>
                </article>
            @endif

            {{-- Aperçu --}}
            <article class="app-shell-panel p-6">
                <div>
                    <h3 class="text-lg font-semibold text-ink">{{ __('Aperçu de la proforma') }}</h3>
                    <p class="mt-1 text-sm text-slate-500">{{ __('Les informations envoyées au client.') }}</p>
                </div>
                <div class="mt-6">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-slate-100 text-left">
                                <th class="pb-2 pr-4 text-sm font-semibold text-slate-500">{{ __('Description') }}</th>
                                <th class="pb-2 px-4 text-right text-sm font-semibold text-slate-500 whitespace-nowrap">{{ __('Qté') }}</th>
                                <th class="pb-2 px-4 text-right text-sm font-semibold text-slate-500 whitespace-nowrap">{{ __('PU HT') }}</th>
                                <th class="pb-2 px-4 text-right text-sm font-semibold text-slate-500 whitespace-nowrap">{{ __('TVA') }}</th>
                                <th class="pb-2 pl-4 text-right text-sm font-semibold text-slate-500 whitespace-nowrap">{{ __('Total HT') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-50">
                            @forelse ($p->lines as $line)
                                <tr>
                                    <td class="py-3 pr-4 text-ink">{!! nl2br(e($line->description)) !!}</td>
                                    <td class="py-3 px-4 text-right tabular-nums text-slate-600 whitespace-nowrap">{{ $line->quantity }}</td>
                                    <td class="py-3 px-4 text-right tabular-nums text-slate-600 whitespace-nowrap">{{ format_money($line->unit_price, $p->currency) }}</td>
                                    <td class="py-3 px-4 text-right tabular-nums text-slate-500 whitespace-nowrap">{{ $line->tax_rate }} %</td>
                                    <td class="py-3 pl-4 text-right tabular-nums font-medium text-ink whitespace-nowrap">{{ format_money($line->total, $p->currency) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-4 text-center text-slate-400">{{ __('Aucune ligne.') }}</td></tr>
                            @endforelse
                        </tbody>
                        <tfoot class="border-t border-slate-200">
                            <tr>
                                <td colspan="4" class="pt-4 pr-4 text-right text-sm text-slate-500">{{ __('Sous-total HT') }}</td>
                                <td class="pt-4 pl-4 text-right tabular-nums text-sm text-ink whitespace-nowrap">{{ format_money($p->subtotal, $p->currency) }}</td>
                            </tr>
                            @if ($p->discount > 0)
                                @php $discountAmount = ($p->discount_type ?? 'percent') === 'fixed' ? $p->discount : (int) round($p->subtotal * $p->discount / 100); @endphp
                                <tr>
                                    <td colspan="4" class="pt-1 pr-4 text-right text-sm text-emerald-600">{{ ($p->discount_type ?? 'percent') === 'fixed' ? __('Remise') : __('Remise (:rate%)', ['rate' => $p->discount]) }}</td>
                                    <td class="pt-1 pl-4 text-right tabular-nums text-sm text-emerald-600 whitespace-nowrap">− {{ format_money($discountAmount, $p->currency) }}</td>
                                </tr>
                            @endif
                            <tr>
                                <td colspan="4" class="pt-1 pr-4 text-right text-sm text-slate-500">{{ __('TVA') }}</td>
                                <td class="pt-1 pl-4 text-right tabular-nums text-sm text-ink whitespace-nowrap">{{ format_money($p->tax_amount, $p->currency) }}</td>
                            </tr>
                            <tr>
                                <td colspan="4" class="pt-2 pr-4 text-right text-base font-semibold text-ink">{{ __('Total TTC') }}</td>
                                <td class="pt-2 pl-4 text-right tabular-nums text-base font-bold text-ink whitespace-nowrap">{{ format_money($p->total, $p->currency) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                @if ($p->notes)
                    <div class="mt-6 rounded-xl border border-slate-100 bg-slate-50 px-4 py-3 text-sm text-slate-700">
                        <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Notes') }}</p>
                        {{ $p->notes }}
                    </div>
                @endif
            </article>

            {{-- Bon de commande (visible dès qu'un BC a été enregistré, formel ou non) --}}
            @if ($p->po_reference || $p->has_no_formal_po || $p->po_received_at || $p->po_notes || $p->po_file_path)
                <article class="app-shell-panel p-6">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-semibold text-ink">{{ __('Bon de commande') }}</h3>
                            <p class="mt-1 text-sm text-slate-500">{{ __('Détails du BC associé à cette proforma.') }}</p>
                        </div>
                        @if (in_array($p->status, [ProposalDocumentStatus::Accepted, ProposalDocumentStatus::PoReceived], true))
                            <button type="button" wire:click="openPoModal" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 transition hover:border-primary/30 hover:text-primary">
                                <flux:icon name="pencil-square" class="size-4" /> {{ __('Modifier') }}
                            </button>
                        @endif
                    </div>

                    <dl class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        @if ($p->has_no_formal_po)
                            <div class="sm:col-span-2">
                                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Type d\'accord') }}</dt>
                                <dd class="mt-1 inline-flex items-center gap-2 rounded-full bg-amber-50 px-3 py-1 text-sm font-medium text-amber-700 ring-1 ring-inset ring-amber-200">
                                    <flux:icon name="chat-bubble-left-right" class="size-4" />
                                    {{ __('Pas de BC formel (accord verbal, WhatsApp, etc.)') }}
                                </dd>
                            </div>
                        @else
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Référence du BC') }}</dt>
                                <dd class="mt-1 text-sm font-semibold text-ink">{{ $p->po_reference ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Date de réception') }}</dt>
                                <dd class="mt-1 text-sm font-semibold text-ink">{{ $p->po_received_at ? format_date($p->po_received_at) : '—' }}</dd>
                            </div>
                        @endif

                        @if ($p->po_file_path)
                            <div class="sm:col-span-2">
                                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Fichier joint') }}</dt>
                                <dd class="mt-1">
                                    <button type="button" wire:click="downloadPoFile" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 transition hover:border-primary/30 hover:text-primary">
                                        <flux:icon name="document" class="size-4 text-slate-400" />
                                        {{ basename($p->po_file_path) }}
                                        <flux:icon name="arrow-down-tray" class="size-4 text-slate-400" />
                                    </button>
                                </dd>
                            </div>
                        @endif

                        @if ($p->po_notes)
                            <div class="sm:col-span-2">
                                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('Notes') }}</dt>
                                <dd class="mt-1 rounded-xl border border-slate-100 bg-slate-50 px-4 py-3 text-sm text-slate-700">{{ $p->po_notes }}</dd>
                            </div>
                        @endif
                    </dl>
                </article>
            @endif

            {{-- Activité --}}
            <article class="app-shell-panel p-6">
                <h3 class="text-lg font-semibold text-ink">{{ __('Activité') }}</h3>
                <p class="mt-1 text-sm text-slate-500">{{ __('Les jalons clés de cette proforma.') }}</p>
                <div class="mt-5">
                    <x-proposals.activity-feed :document="$p" />
                </div>
            </article>
        </div>

        {{-- Colonne droite : client + actions. Full width sur mobile, col 3 sur lg+ --}}
        <div class="flex w-full flex-col gap-6">
            {{-- Carte client --}}
            <x-client-card :client="$p->client" no-client-message="Aucun client renseigné sur cette proforma." />

            {{-- Actions : principale + menu --}}
            @php
                $isExpired = ! $p->invoice
                    && ($p->status === ProposalDocumentStatus::Expired
                        || ($p->status === ProposalDocumentStatus::Sent && $p->valid_until && $p->valid_until->isPast()));
            @endphp
            <article class="app-shell-panel p-6 lg:sticky lg:top-6" x-data="{ menuOpen: false }" @click.outside="menuOpen = false">
                <h3 class="text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">{{ __('Actions') }}</h3>

                <div class="mt-4 space-y-2">
                    @if ($p->invoice)
                        <a href="{{ route('pme.invoices.show', $p->invoice) }}" wire:navigate class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-primary-strong" data-action="view-invoice">
                            <flux:icon name="arrow-right" class="size-4" /> {{ __('Voir la facture liée') }}
                        </a>
                    @elseif ($p->status === ProposalDocumentStatus::Draft)
                        <button type="button" wire:click="openSendModal" class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-primary-strong" data-action="primary-send">
                            <flux:icon name="paper-airplane" class="size-4" /> {{ __('Envoyer la proforma') }}
                        </button>
                    @elseif ($isExpired)
                        <button type="button" wire:click="openExtendValidityModal" class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-primary-strong" data-action="primary-extend">
                            <flux:icon name="calendar-days" class="size-4" /> {{ __('Prolonger la validité') }}
                        </button>
                    @elseif ($p->status === ProposalDocumentStatus::Sent)
                        <button type="button" wire:click="openAcceptModal" class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-primary-strong" data-action="primary-accept">
                            <flux:icon name="check-circle" class="size-4" /> {{ __('Marquer comme acceptée') }}
                        </button>
                        <button type="button" wire:click="openDeclineModal" class="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:border-primary/30 hover:text-primary" data-action="primary-decline">
                            <flux:icon name="x-circle" class="size-4" /> {{ __('Marquer comme refusée') }}
                        </button>
                    @elseif (in_array($p->status, [ProposalDocumentStatus::Accepted, ProposalDocumentStatus::PoReceived], true))
                        @php $hasBc = $p->po_reference || $p->has_no_formal_po; @endphp
                        @if (! $hasBc)
                            <button type="button" wire:click="openPoModal" class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-primary-strong" data-action="primary-add-po">
                                <flux:icon name="document-check" class="size-4" /> {{ __('Ajouter un Bon de Commande') }}
                            </button>
                            <button type="button" wire:click="requestConvert" class="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:border-primary/30 hover:text-primary" data-action="primary-convert">
                                <flux:icon name="document-arrow-up" class="size-4" /> {{ __('Convertir en facture') }}
                            </button>
                        @else
                            <button type="button" wire:click="requestConvert" class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-primary-strong" data-action="primary-convert">
                                <flux:icon name="document-arrow-up" class="size-4" /> {{ __('Convertir en facture') }}
                            </button>
                        @endif
                    @endif

                    {{-- Menu Actions --}}
                    <div class="relative">
                        <button type="button" @click="menuOpen = !menuOpen" class="relative flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:border-primary/30 hover:text-primary" data-action="menu-toggle">
                            <flux:icon name="ellipsis-horizontal" class="size-4" />
                            <span>{{ __('Autres actions') }}</span>
                            <flux:icon name="chevron-down" class="absolute right-4 size-4" />
                        </button>
                        <div x-show="menuOpen" x-cloak x-transition class="absolute right-0 left-0 z-30 mt-2 origin-top overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg">
                            <a href="{{ route('pme.proformas.pdf', $p) }}" target="_blank" class="flex items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">
                                <flux:icon name="eye" class="size-4 text-slate-400" /> {{ __('Aperçu PDF') }}
                            </a>
                            <a href="{{ route('pme.proformas.pdf', $p) }}" download target="_blank" class="flex items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">
                                <flux:icon name="arrow-down-tray" class="size-4 text-slate-400" /> {{ __('Télécharger PDF') }}
                            </a>

                            @if ($this->isEditable)
                                <a href="{{ route('pme.proformas.edit', $p) }}" wire:navigate class="flex items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" data-action="edit">
                                    <flux:icon name="pencil-square" class="size-4 text-slate-400" /> {{ __('Modifier') }}
                                </a>
                            @endif

                            @if ($p->status === ProposalDocumentStatus::Sent && ! $isExpired)
                                <button type="button" wire:click="openSendModal" @click="menuOpen = false" class="flex w-full items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" data-action="resend">
                                    <flux:icon name="paper-airplane" class="size-4 text-slate-400" /> {{ __('Renvoyer') }}
                                </button>
                                <button type="button" wire:click="openExtendValidityModal" @click="menuOpen = false" class="flex w-full items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" data-action="extend">
                                    <flux:icon name="calendar-days" class="size-4 text-slate-400" /> {{ __('Prolonger la validité') }}
                                </button>
                            @endif

                            @if (in_array($p->status, [ProposalDocumentStatus::Accepted, ProposalDocumentStatus::PoReceived], true) && ($p->po_reference || $p->has_no_formal_po))
                                <button type="button" wire:click="openPoModal" @click="menuOpen = false" class="flex w-full items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" data-action="po-edit">
                                    <flux:icon name="document-check" class="size-4 text-slate-400" /> {{ __('Modifier le Bon de Commande') }}
                                </button>
                            @endif

                            <button type="button" wire:click="duplicate" @click="menuOpen = false" class="flex w-full items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" data-action="duplicate">
                                <flux:icon name="document-duplicate" class="size-4 text-slate-400" /> {{ __('Dupliquer') }}
                            </button>

                            @if ($p->status === ProposalDocumentStatus::Sent && ! $isExpired)
                                <button type="button" wire:click="openCancelModal" @click="menuOpen = false" class="flex w-full items-center gap-3 px-4 py-2 text-sm text-rose-600 hover:bg-rose-50" data-action="cancel">
                                    <flux:icon name="no-symbol" class="size-4" /> {{ __('Annuler') }}
                                </button>
                            @endif

                            @if (in_array($p->status, [ProposalDocumentStatus::Declined, ProposalDocumentStatus::Cancelled], true) || $isExpired)
                                <button type="button" wire:click="archive" @click="menuOpen = false" class="flex w-full items-center gap-3 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" data-action="archive">
                                    <flux:icon name="archive-box" class="size-4 text-slate-400" /> {{ __('Archiver') }}
                                </button>
                            @endif

                            @if ($p->status === ProposalDocumentStatus::Draft)
                                <button type="button" wire:click="requestDelete" @click="menuOpen = false" class="flex w-full items-center gap-3 px-4 py-2 text-sm text-rose-600 hover:bg-rose-50" data-action="delete">
                                    <flux:icon name="trash" class="size-4" /> {{ __('Supprimer') }}
                                </button>
                            @endif
                        </div>
                    </div>
                </div>

                @if ($p->client_id)
                    <div class="mt-5 border-t border-slate-100 pt-4">
                        <a href="{{ route('pme.clients.show', $p->client_id) }}" wire:navigate class="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:border-primary/30 hover:text-primary">
                            <flux:icon name="user" class="size-4" /> {{ __('Voir le client') }}
                        </a>
                    </div>
                @endif
            </article>
        </div>
    </section>

    <x-ui.confirm-modal
        :confirm-id="$confirmConvert"
        :title="__('Convertir en facture')"
        :description="__('Cette proforma sera convertie en facture brouillon. Vous pourrez la modifier avant de l\'envoyer.')"
        confirm-action="convertToInvoice"
        cancel-action="cancelConvert"
        :confirm-label="__('Convertir')"
        variant="primary"
    />

    <x-ui.confirm-modal
        :confirm-id="$confirmDelete"
        :title="__('Supprimer la proforma')"
        :description="__('Cette action est irréversible. La proforma sera définitivement supprimée.')"
        confirm-action="deleteProforma"
        cancel-action="cancelDelete"
        :confirm-label="__('Supprimer')"
    />

    {{-- Modal : Enregistrer un bon de commande --}}
    @if ($showPoModal)
        <div class="relative z-50" role="dialog" aria-modal="true" x-data @keydown.escape.window="$wire.closePoModal()">
            <div class="fixed inset-0 bg-slate-500/75" aria-hidden="true"></div>
            <div class="fixed inset-0 z-10 overflow-y-auto">
                <div class="flex min-h-full items-end justify-center p-4 sm:items-center">
                    <div class="relative w-full max-w-xl overflow-hidden rounded-2xl bg-white text-left shadow-xl">
                        <button type="button" wire:click="closePoModal" class="absolute top-4 right-4 z-10 rounded-full border border-slate-200 bg-white p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-700" aria-label="{{ __('Fermer') }}">
                            <flux:icon name="x-mark" class="size-5" />
                        </button>
                        <form wire:submit="recordPurchaseOrder">
                            {{-- Header --}}
                            <div class="flex items-start gap-4 px-6 pt-5 pb-5">
                                <div class="flex size-12 shrink-0 items-center justify-center rounded-full bg-emerald-100">
                                    <flux:icon name="check-circle" class="size-7 text-emerald-700" />
                                </div>
                                <div class="flex-1 pr-12">
                                    <h3 class="text-xl font-semibold text-slate-900">{{ __('Modifier l\'acceptation') }}</h3>
                                    <p class="mt-1 text-base text-slate-500">
                                        {{ $proforma->reference }} · {{ $proforma->client?->name ?? '—' }} · {{ format_money($proforma->total, $proforma->currency) }}
                                    </p>
                                </div>
                            </div>

                            {{-- Body : même composant que sur la modale d'acceptation --}}
                            <div class="border-t border-slate-100 px-6 py-5">
                                <x-proposals.acceptance-form
                                    :mode="$acceptMode"
                                    :po-file="$poFile"
                                    :remove-po-file="$removePoFile"
                                    :existing-po-file-path="$proforma->po_file_path"
                                />
                            </div>

                            {{-- Footer --}}
                            <div class="flex items-center justify-end gap-3 border-t border-slate-100 bg-slate-50 px-6 py-3">
                                <button type="button" wire:click="closePoModal" class="rounded-2xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50">{{ __('Annuler') }}</button>
                                <button type="submit" class="rounded-2xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-500">{{ __('Enregistrer') }}</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <x-invoicing.send-modal
        :title="__('Envoyer la proforma')"
        :show-send-modal="$showSendModal"
        :send-channel="$sendChannel"
        :send-recipient="$sendRecipient"
        :send-country="$sendCountry"
        :send-phone-countries="$sendPhoneCountries"
        :send-open-url="$this->sendOpenUrl"
    />

    <x-ui.cancel-with-reason-modal
        :show="$showCancelModal"
        :title="__('Annuler la proforma')"
    />

    <x-proposals.extend-validity-modal
        :show="$showExtendValidityModal"
        :min-date="now()->addDay()->toDateString()"
    />

    {{-- Modal "Marquer la proforma comme acceptée" --}}
    @if ($showAcceptModal)
        <div class="relative z-50" role="dialog" aria-modal="true" x-data @keydown.escape.window="$wire.closeAcceptModal()">
            <div class="fixed inset-0 bg-slate-500/75" aria-hidden="true"></div>
            <div class="fixed inset-0 z-10 overflow-y-auto">
                <div class="flex min-h-full items-end justify-center p-4 sm:items-center">
                    <div class="relative w-full max-w-xl overflow-hidden rounded-2xl bg-white text-left shadow-xl">
                        <button type="button" wire:click="closeAcceptModal" class="absolute top-4 right-4 z-10 rounded-full border border-slate-200 bg-white p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-700" aria-label="{{ __('Fermer') }}">
                            <flux:icon name="x-mark" class="size-5" />
                        </button>
                        <form wire:submit="confirmAccept">
                            {{-- Header --}}
                            <div class="flex items-start gap-4 px-6 pt-5 pb-5">
                                <div class="flex size-12 shrink-0 items-center justify-center rounded-full bg-emerald-100">
                                    <flux:icon name="check-circle" class="size-7 text-emerald-700" />
                                </div>
                                <div class="flex-1 pr-12">
                                    <h3 class="text-xl font-semibold text-slate-900">{{ __('Marquer la proforma comme acceptée') }}</h3>
                                    <p class="mt-1 text-base text-slate-500">
                                        {{ $p->reference }} · {{ $p->client?->name ?? '—' }} · {{ format_money($p->total, $p->currency) }}
                                    </p>
                                </div>
                            </div>

                            {{-- Body --}}
                            <div class="border-t border-slate-100 px-6 py-5">
                                <x-proposals.acceptance-form
                                    :mode="$acceptMode"
                                    :po-file="$poFile"
                                    :remove-po-file="$removePoFile"
                                />

                                <div class="mt-5 flex items-start gap-2 rounded-xl bg-emerald-50 px-3 py-2.5 text-sm text-emerald-800">
                                    <flux:icon name="information-circle" class="size-4 shrink-0 text-emerald-600" />
                                    <span>{{ __("Une fois acceptée, vous pourrez convertir cette proforma en facture.") }}</span>
                                </div>
                            </div>

                            {{-- Footer --}}
                            <div class="flex items-center justify-end gap-3 border-t border-slate-100 bg-slate-50 px-6 py-3">
                                <button type="button" wire:click="closeAcceptModal" class="rounded-2xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50">{{ __('Annuler') }}</button>
                                <button type="submit" class="rounded-2xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-500">{{ __("Confirmer l'acceptation") }}</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Modal "Marquer comme refusée" --}}
    @if ($showDeclineModal)
        <div class="relative z-50" role="dialog" aria-modal="true" x-data @keydown.escape.window="$wire.closeDeclineModal()">
            <div class="fixed inset-0 bg-slate-500/75" aria-hidden="true"></div>
            <div class="fixed inset-0 z-10 overflow-y-auto">
                <div class="flex min-h-full items-end justify-center p-4 sm:items-center">
                    <div class="relative overflow-hidden rounded-2xl bg-white text-left shadow-xl sm:w-full sm:max-w-lg">
                        <button type="button" wire:click="closeDeclineModal" class="absolute top-4 right-4 z-10 rounded-full border border-slate-200 bg-white p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-700" aria-label="{{ __('Fermer') }}">
                            <flux:icon name="x-mark" class="size-5" />
                        </button>
                        <form wire:submit="confirmDecline">
                            <div class="bg-white px-6 pt-5 pb-4">
                                <div class="flex items-start gap-4">
                                    <div class="flex size-12 shrink-0 items-center justify-center rounded-full bg-rose-100">
                                        <flux:icon name="x-circle" class="size-7 text-rose-600" />
                                    </div>
                                    <div class="flex-1 pr-8">
                                        <h3 class="text-xl font-semibold text-slate-900">{{ __('Marquer la proforma comme refusée') }}</h3>
                                        <p class="mt-1 text-base text-slate-500">
                                            {{ $p->reference }} · {{ $p->client?->name ?? '—' }} · {{ format_money($p->total, $p->currency) }}
                                        </p>

                                        <div class="mt-4">
                                            <label for="decline-reason" class="block text-sm font-medium text-slate-700">{{ __('Motif (optionnel)') }}</label>
                                            <textarea
                                                id="decline-reason"
                                                wire:model="declineReason"
                                                rows="3"
                                                placeholder="{{ __('Ex. : prix non retenu, projet abandonné…') }}"
                                                class="mt-2 block w-full rounded-2xl border border-slate-200 bg-slate-50/80 px-4 py-3 text-base text-ink focus:border-primary/40 focus:outline-none focus:ring-2 focus:ring-primary/10"
                                            ></textarea>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="flex items-center justify-end gap-3 border-t border-slate-100 bg-slate-50 px-6 py-3">
                                <button type="button" wire:click="closeDeclineModal" class="rounded-2xl bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50">{{ __('Annuler') }}</button>
                                <button type="submit" class="rounded-2xl bg-rose-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-rose-500">{{ __('Confirmer le refus') }}</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
