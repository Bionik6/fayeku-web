<?php

use App\Enums\PME\InvoiceStatus;
use App\Enums\PME\ProposalDocumentStatus;
use App\Models\Auth\Company;
use App\Models\PME\Client;
use App\Models\PME\Invoice;
use App\Models\PME\ProposalDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * VERROU — résilience du template PDF face à des dates manquantes.
 *
 * En prod (demo.fayeku.sn) un devis sans `issued_at` a fait planter la route
 * publique `/d/{code}/pdf` en 500 : le template `pdf/document.blade.php`
 * appelait `$doc->issued_at->locale('fr_FR')` sur null. Même risque pour
 * `valid_until` (devis/proforma) et `due_at` (facture).
 *
 * Le template doit se dégrader proprement : fallback sur `created_at` pour la
 * date d'émission, et ligne masquée quand la seconde date manque.
 */
function bootstrapDatelessDocs(): array
{
    $company = Company::factory()->create(['type' => 'sme', 'name' => 'PME Test']);
    $client = Client::factory()->create(['company_id' => $company->id, 'name' => 'Client Démo']);

    $quote = ProposalDocument::factory()->quote()->create([
        'company_id' => $company->id,
        'client_id' => $client->id,
        'status' => ProposalDocumentStatus::Sent,
        'issued_at' => null,
        'valid_until' => null,
    ]);

    $invoice = Invoice::factory()->create([
        'company_id' => $company->id,
        'client_id' => $client->id,
        'status' => InvoiceStatus::Sent,
        'issued_at' => null,
        'due_at' => null,
    ]);

    return compact('company', 'client', 'quote', 'invoice');
}

test('GET /d/{code}/pdf — devis sans issued_at ni valid_until : 200 + PDF, pas de 500', function () {
    ['quote' => $quote] = bootstrapDatelessDocs();

    $response = $this->get('/d/'.$quote->public_code.'/pdf');

    $response->assertSuccessful();
    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($response->getContent())->toStartWith('%PDF');
});

test('GET /f/{code}/pdf — facture sans issued_at ni due_at : 200 + PDF, pas de 500', function () {
    ['invoice' => $invoice] = bootstrapDatelessDocs();

    $response = $this->get('/f/'.$invoice->public_code.'/pdf');

    $response->assertSuccessful();
    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and($response->getContent())->toStartWith('%PDF');
});

test('le template retombe sur created_at quand issued_at manque', function () {
    ['quote' => $quote] = bootstrapDatelessDocs();

    $doc = ProposalDocument::query()
        ->with(['company', 'client', 'lines'])
        ->findOrFail($quote->id);

    $html = view('pdf.document', [
        'doc' => $doc,
        'type' => 'quote',
        'logoBase64' => null,
    ])->render();

    expect($html)
        ->toContain($doc->reference)
        ->toContain(e("Date d'émission"))
        ->toContain($doc->created_at->locale('fr_FR')->translatedFormat('j F Y'))
        ->not->toContain(e("Valide jusqu'au"));
});
