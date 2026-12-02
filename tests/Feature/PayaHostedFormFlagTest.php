<?php

namespace Tests\Feature;

use Modules\Outbound\Adapters\PayaAdapter;
use Modules\Outbound\Services\PayaAccountFormService;
use Tests\TestCase;

/**
 * Without PAYA_DEVELOPER_ID the payment page must use SimpHub's bank form straight away and
 * never ask for Paya's hosted form (that request only failed and logged "could not load").
 */
class PayaHostedFormFlagTest extends TestCase
{
    public function test_hosted_form_is_off_without_a_developer_id(): void
    {
        config(['services.paya.developer_id' => null]);
        putenv('PAYA_DEVELOPER_ID');
        unset($_ENV['PAYA_DEVELOPER_ID'], $_SERVER['PAYA_DEVELOPER_ID']);

        $this->assertFalse(PayaAccountFormService::isConfigured());
        $this->assertFalse(app(PayaAdapter::class)->hostedFieldsConfig('mid')->metadata['hosted_form']);
    }

    public function test_hosted_form_is_on_with_a_developer_id(): void
    {
        config(['services.paya.developer_id' => 'dev-123']);

        $this->assertTrue(PayaAccountFormService::isConfigured());
        $this->assertTrue(app(PayaAdapter::class)->hostedFieldsConfig('mid')->metadata['hosted_form']);
    }
}
