<?php

use App\Enums\PME\InvoiceStatus;
use App\Enums\PME\ProposalDocumentStatus;
use App\Enums\Shared\QuotaType;
use App\Models\Auth\AccountantCompany;
use App\Models\Auth\Company;
use App\Models\Compta\ExportHistory;
use App\Models\PME\Client;
use App\Models\PME\Invoice;
use App\Models\PME\ProposalDocument;
use App\Models\Shared\User;
use App\Services\Compta\ExcelExporter;
use App\Services\Shared\QuotaService;
use App\Support\SafeUploadExtension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

/**
 * Crée un propriétaire de PME rattaché à une entreprise (onboarding terminé).
 *
 * @return array{user: User, company: Company}
 */
function makeSmeOwner(): array
{
    $user = User::factory()->create(['profile_type' => 'sme']);
    $company = Company::factory()->create(['type' => 'sme']);
    $company->users()->attach($user->id, ['role' => 'owner']);

    return compact('user', 'company');
}

function makeSentInvoice(Company $company): Invoice
{
    $client = Client::factory()->create(['company_id' => $company->id]);

    return Invoice::factory()->forCompany($company)->withClient($client)->create([
        'currency' => 'XOF',
    ]);
}

/**
 * Cabinet comptable avec une PME suivie et une PME hors portefeuille.
 *
 * @return array{user: User, firm: Company, ownSme: Company, foreignSme: Company}
 */
function makeFirmWithPortfolio(): array
{
    $user = User::factory()->accountantFirm()->create();
    $firm = Company::factory()->accountantFirm()->create();
    $firm->users()->attach($user->id, ['role' => 'admin']);

    $ownSme = Company::factory()->create(['type' => 'sme']);
    AccountantCompany::create([
        'accountant_firm_id' => $firm->id,
        'sme_company_id' => $ownSme->id,
        'started_at' => now()->subMonths(3),
    ]);

    $foreignSme = Company::factory()->create(['type' => 'sme']);

    return compact('user', 'firm', 'ownSme', 'foreignSme');
}

// ─── Rate limiting des PDF publics ───────────────────────────────────────────

test('les PDF publics sont protégés par un throttle (429 au-delà de la limite)', function () {
    // Le throttle s'applique avant la résolution du modèle : des codes invalides
    // (404) consomment quand même un jeton, ce qui évite de générer 30 PDF réels.
    foreach (range(1, 30) as $i) {
        $this->get('/f/NOPE'.str_pad((string) $i, 4, '0', STR_PAD_LEFT).'/pdf')
            ->assertNotFound();
    }

    $this->get('/f/NOPE0031/pdf')->assertStatus(429);
});

test('le throttle des PDF publics couvre devis, proformas et factures', function () {
    foreach (['pme.invoices.pdf', 'pme.quotes.pdf', 'pme.proformas.pdf'] as $name) {
        $route = Route::getRoutes()->getByName($name);

        expect($route)->not->toBeNull("La route {$name} doit exister")
            ->and($route->gatherMiddleware())->toContain('throttle:public-pdf');
    }
});

test('un PDF public valide reste accessible sans authentification', function () {
    ['company' => $company] = makeSmeOwner();
    $invoice = makeSentInvoice($company);

    $response = $this->get(route('pme.invoices.pdf', $invoice));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('application/pdf');
});

// ─── Rate limiting des formulaires publics (anti email-bombing) ──────────────

test('le formulaire de contact public est protégé par un throttle', function () {
    $route = Route::getRoutes()->getByName('marketing.contact.store');

    expect($route->gatherMiddleware())->toContain('throttle:public-form');
});

test('le formulaire candidature cabinet public est protégé par un throttle', function () {
    $route = Route::getRoutes()->getByName('marketing.accountants.join.store');

    expect($route->gatherMiddleware())->toContain('throttle:public-form');
});

test('le throttle public-form bloque après 5 soumissions par minute', function () {
    foreach (range(1, 5) as $i) {
        // Payload volontairement invalide : le throttle compte avant la
        // validation, donc le redirect 302 d'erreur consomme aussi un jeton
        // (et aucun e-mail n'est envoyé puisque la validation échoue).
        $this->post('/contact', [])->assertStatus(302);
    }

    $this->post('/contact', [])->assertStatus(429);
});

// ─── Anti-confusion de type sur les codes publics ────────────────────────────

test('le public_code d\'un devis ne peut pas être servi via la route proforma', function () {
    ['company' => $company] = makeSmeOwner();
    $quote = ProposalDocument::factory()->quote()->create([
        'company_id' => $company->id,
        'status' => ProposalDocumentStatus::Sent,
    ]);

    // Route proforma (/p) scopée ofType(Proforma) → un code de devis n'existe pas.
    $this->get('/p/'.$quote->public_code.'/pdf')->assertNotFound();
    // La route devis (/d) le sert correctement.
    $this->get('/d/'.$quote->public_code.'/pdf')->assertOk();
});

// ─── Isolation multi-tenant (IDOR) ───────────────────────────────────────────

test('un propriétaire de PME ne peut pas ouvrir la facture d\'une autre entreprise', function () {
    ['company' => $companyA] = makeSmeOwner();
    $invoiceA = makeSentInvoice($companyA);

    ['user' => $userB] = makeSmeOwner();

    $this->actingAs($userB)
        ->get(route('pme.invoices.show', $invoiceA))
        ->assertNotFound();
});

// ─── Upload de logo : extension dérivée du contenu, pas du nom client ─────────

test('le logo uploadé est stocké avec une extension dérivée du contenu, pas du nom client', function () {
    Storage::fake();
    ['user' => $user, 'company' => $company] = makeSmeOwner();

    // Le nom client porte l'extension « .jpeg ». L'ancien code la recopiait
    // telle quelle (`getClientOriginalExtension()`) ; le code durci dérive
    // l'extension du MIME réel et normalise image/jpeg → « jpg ».
    $file = UploadedFile::fake()->image('logo.jpeg', 64, 64);

    Livewire::actingAs($user)
        ->test('pages::pme.settings.index')
        ->set('logoUpload', $file)
        ->assertHasNoErrors();

    $company->refresh();

    expect($company->logo_path)
        ->toEndWith('.jpg')
        ->not->toEndWith('.jpeg');
});

test('un logo non-image est rejeté par la validation', function () {
    Storage::fake();
    ['user' => $user, 'company' => $company] = makeSmeOwner();

    $php = UploadedFile::fake()->createWithContent('evil.php', '<?php echo "pwn"; ?>');

    Livewire::actingAs($user)
        ->test('pages::pme.settings.index')
        ->set('logoUpload', $php)
        ->assertHasErrors('logoUpload');

    expect($company->refresh()->logo_path)->toBeNull();
});

// ─── QuotaService : incrément raw SQL sécurisé ───────────────────────────────

test('QuotaService::consume incrémente l\'usage de façon cumulative', function () {
    ['company' => $company] = makeSmeOwner();
    $service = app(QuotaService::class);

    $service->consume($company, QuotaType::Reminders, 1);
    $service->consume($company, QuotaType::Reminders, 2);

    expect($service->usage($company, QuotaType::Reminders)['used'])->toBe(3);
});

// ─── Compta : isolation inter-cabinets ───────────────────────────────────────

test('un cabinet ne peut pas ouvrir depuis les alertes une facture hors de son portefeuille', function () {
    ['user' => $user, 'foreignSme' => $foreignSme] = makeFirmWithPortfolio();
    $foreignInvoice = makeSentInvoice($foreignSme);

    Livewire::actingAs($user)
        ->test('pages::compta.alerts.index')
        ->call('viewInvoice', $foreignInvoice->id)
        ->assertNotFound();
});

test('un id de facture étrangère injecté dans les alertes ne fuit aucune donnée', function () {
    ['user' => $user, 'foreignSme' => $foreignSme] = makeFirmWithPortfolio();
    $foreignInvoice = makeSentInvoice($foreignSme);

    $component = Livewire::actingAs($user)
        ->test('pages::compta.alerts.index')
        ->set('selectedInvoiceId', $foreignInvoice->id);

    expect($component->instance()->selectedInvoice)->toBeNull();
});

test('un cabinet peut ouvrir depuis les alertes une facture de son portefeuille', function () {
    ['user' => $user, 'ownSme' => $ownSme] = makeFirmWithPortfolio();
    $invoice = makeSentInvoice($ownSme);

    $component = Livewire::actingAs($user)
        ->test('pages::compta.alerts.index')
        ->call('viewInvoice', $invoice->id)
        ->assertSet('selectedInvoiceId', $invoice->id);

    expect($component->instance()->selectedInvoice?->id)->toBe($invoice->id);
});

test('l\'export groupé ignore les PME injectées hors du portefeuille du cabinet', function () {
    Storage::fake('local');
    ['user' => $user, 'firm' => $firm, 'ownSme' => $ownSme, 'foreignSme' => $foreignSme] = makeFirmWithPortfolio();
    makeSentInvoice($ownSme)->update(['issued_at' => now()]);
    makeSentInvoice($foreignSme)->update(['issued_at' => now()]);

    Livewire::actingAs($user)
        ->test('pages::compta.export.index')
        ->call('mountExportModal')
        ->set('clientSelection', 'manual')
        ->set('selectedClientIds', [$ownSme->id, $foreignSme->id])
        ->set('exportFormat', 'excel')
        ->call('generateExport');

    $history = ExportHistory::query()->where('firm_id', $firm->id)->sole();

    expect($history->client_ids)->toBe([$ownSme->id])
        ->and($history->clients_count)->toBe(1);
});

test('l\'export groupé ne génère rien si seules des PME étrangères sont injectées', function () {
    ['user' => $user, 'firm' => $firm, 'foreignSme' => $foreignSme] = makeFirmWithPortfolio();

    Livewire::actingAs($user)
        ->test('pages::compta.export.index')
        ->call('mountExportModal')
        ->set('clientSelection', 'manual')
        ->set('selectedClientIds', [$foreignSme->id])
        ->set('exportFormat', 'excel')
        ->call('generateExport');

    expect(ExportHistory::query()->where('firm_id', $firm->id)->exists())->toBeFalse();
});

// ─── Authentification : limites de débit ─────────────────────────────────────

test('les routes d\'authentification sensibles sont protégées par un throttle', function (string $routeName, string $limiter) {
    $route = Route::getRoutes()->getByName($routeName);

    expect($route)->not->toBeNull("La route {$routeName} doit exister")
        ->and($route->gatherMiddleware())->toContain("throttle:{$limiter}");
})->with([
    'connexion web' => ['login.submit', 'login-ip'],
    'connexion api' => ['api.auth.login', 'login-ip'],
    'mot de passe oublié web' => ['password.email', 'password-reset-link'],
    'mot de passe oublié api' => ['api.auth.forgot-password', 'password-reset-link'],
    'inscription web' => ['register.submit', 'register'],
    'inscription api' => ['api.auth.register', 'register'],
    'reset web' => ['auth.reset-password.submit', 'auth-token'],
    'reset api' => ['api.auth.reset-password', 'auth-token'],
    'activation cabinet' => ['accountant.activation.process', 'auth-token'],
    'vérification OTP web' => ['auth.verify-email.verify', 'otp-verify'],
    'vérification OTP api' => ['api.auth.verify-email', 'otp-verify'],
    'renvoi OTP web' => ['auth.verify-email.resend', 'otp-resend'],
    'renvoi OTP api' => ['api.auth.verify-email.resend', 'otp-resend'],
]);

test('le mot de passe oublié est bloqué après 3 demandes pour la même adresse', function () {
    Notification::fake();
    $user = User::factory()->create();

    foreach (range(1, 3) as $i) {
        $this->post(route('password.email'), ['email' => $user->email])->assertRedirect();
    }

    $this->post(route('password.email'), ['email' => $user->email])->assertTooManyRequests();
});

test('la vérification du code OTP est bloquée après 5 essais par minute', function () {
    $user = User::factory()->unverified()->create();

    foreach (range(1, 5) as $i) {
        $this->actingAs($user)
            ->post(route('auth.verify-email.verify'), ['code' => '000000'])
            ->assertRedirect();
    }

    $this->actingAs($user)
        ->post(route('auth.verify-email.verify'), ['code' => '000000'])
        ->assertTooManyRequests();
});

// ─── Authentification : reset de mot de passe ───────────────────────────────

test('le reset de mot de passe ne connecte pas un compte inactif', function () {
    $user = User::factory()->inactive()->create();
    $token = Password::broker()->createToken($user);

    $this->post(route('auth.reset-password.submit'), [
        'email' => $user->email,
        'token' => $token,
        'password' => 'N0uveau-Passw0rd!',
        'password_confirmation' => 'N0uveau-Passw0rd!',
    ])->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Hash::check('N0uveau-Passw0rd!', $user->fresh()->password))->toBeTrue();
});

test('le reset de mot de passe connecte toujours un compte actif', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);

    $this->post(route('auth.reset-password.submit'), [
        'email' => $user->email,
        'token' => $token,
        'password' => 'N0uveau-Passw0rd!',
        'password_confirmation' => 'N0uveau-Passw0rd!',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);
});

// ─── Uploads : extension dérivée du contenu ──────────────────────────────────

test('SafeUploadExtension ignore l\'extension fournie par le client', function (string $clientName, string $detectedMime, string $expected) {
    // Le faux fichier rapporte `$detectedMime`, comme le ferait finfo sur le
    // contenu réel d'un upload en production.
    $file = UploadedFile::fake()->create($clientName, 1, $detectedMime);

    expect(SafeUploadExtension::for($file, fallback: 'bin'))->toBe($expected);
})->with([
    'pdf nommé .html' => ['preuve.html', 'application/pdf', 'pdf'],
    'jpeg nommé .php5' => ['photo.php5', 'image/jpeg', 'jpg'],
    'html nommé .pdf' => ['preuve.pdf', 'text/html', 'bin'],
]);

test('la preuve de paiement est stockée avec une extension dérivée du contenu', function () {
    Storage::fake();
    ['user' => $user, 'company' => $company] = makeSmeOwner();
    $client = Client::factory()->create(['company_id' => $company->id]);
    $invoice = Invoice::factory()->forCompany($company)->withClient($client)->create([
        'status' => InvoiceStatus::Sent,
        'total' => 100_000,
        'amount_paid' => 0,
    ]);

    // Contenu détecté comme PDF mais nom client en « .html » : l'ancien code
    // stockait « proof-….html », le code durci stocke « proof-….pdf ».
    $proof = UploadedFile::fake()->create('preuve.html', 10, 'application/pdf');

    Livewire::actingAs($user)
        ->test('pages::pme.invoices.show', ['invoice' => $invoice])
        ->call('openPaymentModal')
        ->set('paymentAmount', '50000')
        ->set('paymentProofFile', $proof)
        ->call('recordPayment')
        ->assertHasNoErrors();

    $proofPath = $invoice->payments()->sole()->proof_file_path;

    expect($proofPath)->toEndWith('.pdf');
    Storage::assertExists($proofPath);
});

// ─── Exports : injection de formule ──────────────────────────────────────────

test('l\'export Excel comptable écrit les noms de client en texte, jamais en formule', function () {
    $company = Company::factory()->create(['type' => 'sme', 'name' => '@SUM(A1:A9)']);
    $client = Client::factory()->create([
        'company_id' => $company->id,
        'name' => '=HYPERLINK("https://evil.test","Cliquez")',
    ]);
    $invoice = Invoice::factory()->forCompany($company)->withClient($client)->create([
        'reference' => '+FAC-001',
        'issued_at' => now(),
    ]);

    $path = app(ExcelExporter::class)->export(collect([$invoice->load(['client', 'company'])]));
    $sheet = IOFactory::load($path)->getActiveSheet();

    foreach (['C2', 'H2', 'I2'] as $coordinate) {
        expect($sheet->getCell($coordinate)->getDataType())->toBe(DataType::TYPE_STRING);
    }

    expect($sheet->getCell('H2')->getValue())->toBe('=HYPERLINK("https://evil.test","Cliquez")');

    @unlink($path);
});

test('l\'export CSV de trésorerie neutralise les formules dans les cellules texte', function () {
    ['user' => $user, 'company' => $company] = makeSmeOwner();
    $client = Client::factory()->create(['company_id' => $company->id, 'name' => '=cmd|calc!A1']);
    Invoice::factory()->forCompany($company)->withClient($client)->create([
        'status' => InvoiceStatus::Sent,
        'issued_at' => now()->subDays(5),
        'due_at' => now()->addDays(10),
        'total' => 100_000,
        'amount_paid' => 0,
    ]);

    $csv = $this->actingAs($user)
        ->get(route('pme.treasury.export', ['period' => '90d']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain("'=cmd|calc!A1")
        ->not->toMatch('/(^|,)=cmd/m');
});

// ─── En-têtes de sécurité HTTP ───────────────────────────────────────────────

test('les réponses web portent les en-têtes de sécurité', function () {
    $response = $this->get(route('home'));

    $response->assertSuccessful()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy');
});

test('HSTS n\'est pas envoyé hors production', function () {
    $this->get(route('home'))->assertHeaderMissing('Strict-Transport-Security');
});
