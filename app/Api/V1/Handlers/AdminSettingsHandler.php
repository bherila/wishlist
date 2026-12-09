<?php

namespace App\Api\V1\Handlers;

use App\Support\DeploymentSettings;
use App\Support\ProviderAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** admin.settings.get: the deployment's settings for a provider administrator, never its secrets. */
final class AdminSettingsHandler extends Handler
{
    public function show(Request $request, DeploymentSettings $settings): JsonResponse
    {
        abort_unless(app(ProviderAdministration::class)->allows($this->actor($request)), 403);

        return $this->data($settings->report());
    }
}
