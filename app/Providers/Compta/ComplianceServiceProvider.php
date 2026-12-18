<?php

namespace App\Providers\Compta;

use App\Services\Compta\ComplianceService;
use App\Services\Compta\DGIDConnector;
use App\Services\Compta\FNEFiscalConnector;
use Illuminate\Support\ServiceProvider;

class ComplianceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ComplianceService::class, fn (): ComplianceService => new ComplianceService(array_values(array_filter([
            new FNEFiscalConnector,
            // DGID en suspens (cadre officiel non publié) : sans ce connecteur,
            // les factures SN sont simplement ignorées par la certification.
            config('fayeku.dgid_enabled') ? new DGIDConnector : null,
        ]))));
    }

    public function boot(): void
    {
        //
    }
}
