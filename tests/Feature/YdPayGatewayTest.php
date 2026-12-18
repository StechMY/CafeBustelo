<?php

namespace Tests\Feature;

use App\Data\Dashboard\DashboardFilterData;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\RechargeRequests\Pages\ListRechargeRequests;
use App\Filament\Resources\RechargeRequests\Pages\ViewRechargeRequest;
use App\Filament\Resources\RechargeRequests\RechargeRequestResource;
use App\Filament\Resources\WithdrawRequests\Pages\ListWithdrawRequests;
use App\Filament\Resources\WithdrawRequests\Pages\ViewWithdrawRequest;
use App\Filament\Widgets\PlatformOverviewStats;
use App\Http\Controllers\Api\RechargeController;
use App\Models\AdminUser;
use App\Models\PaymentGatewayEvent;
use App\Models\RechargeRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\WithdrawRequest;
use App\Services\Dashboard\CafeDashboardMetricsService;
use App\Services\PaymentGateway\PaymentGatewayEventRecorder;
use App\Services\PaymentGateway\Qc168CallbackService;
use App\Services\PaymentGateway\Qc168Gateway;
use App\Services\PaymentGateway\Qc168WithdrawalPayoutService;
use App\Services\PaymentGateway\YdPayGateway;
use App\Services\PaymentGateway\YdPayWithdrawalService;
use App\Services\Recharge\YdPayRechargeService;
use App\Services\RechargeApprovalService;
use App\Services\Settings\YdPaySettings;
use App\Support\Api\ApiFormatter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class YdPayGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=:memory:');
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = ':memory:';
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'services.ydpay.enabled' => true, 'services.ydpay.deposit_enabled' => true,
            'services.ydpay.withdraw_enabled' => true, 'services.ydpay.secret' => 'DOC_DEMO_KEY_ONLY',
            'services.ydpay.merchant_id' => '502002001', 'services.ydpay.base_url' => 'https://gateway.example',
            'services.ydpay.deposit_gateway_id' => '19', 'services.ydpay.withdraw_gateway_id' => '22',
            'services.ydpay.callback_ips' => ['127.0.0.1'], 'app.url' => 'https://merchant.example',
            'third_party.outbound_proxy' => 'http://proxy.example:3128']);
        $this->artisan('migrate:fresh')->run();
        Http::preventStrayRequests();
    }

    public function test_documented_signature_vector_and_exact_minor_units(): void
    {
        $gateway = app(YdPayGateway::class);
        $this->assertSame('5D6A79908798F7E6D3DEB5EB92D3CA16', $gateway->sign([
            'mchId' => '100000000', 'reqTime' => '20261006120000', 'version' => '1.0',
        ]));
        $this->assertSame('27900000', $gateway->minorAmount('279000.00'));
        $this->assertSame('5000001', $gateway->minorAmount('50000.01'));
        $payload = $this->signed(['zero' => '0', 'boolean' => false, 'spaces' => ' x ', 'empty' => '']);
        $this->assertTrue($gateway->verify($payload));
        $payload['spaces'] = 'x';
        $this->assertFalse($gateway->verify($payload));
    }

    public function test_deposit_uses_form_payload_and_waits_for_verified_callback(): void
    {
        $this->freezeTime();
        Http::fake(['gateway.example/*' => Http::response($this->signed([
            'retCode' => '0', 'payOrderId' => '123456789012345', 'payJumpUrl' => 'https://cashier.example/pay',
        ]))]);
        $order = app(YdPayRechargeService::class)->create($this->user(), '50000.01', '127.0.0.1');
        Http::assertSent(fn ($request) => $request['amount'] === '5000001' && $request['currency'] === 'VND'
            && $request['gatewayId'] === '19' && preg_match('/^[0-9]{1,30}$/', $request['mchOrderNo'])
            && $request['notifyUrl'] === 'https://merchant.example/payment-gateway/ydpay/deposit/callback'
            && str_contains($request->header('Content-Type')[0], 'application/x-www-form-urlencoded'));
        $this->assertSame('pending', $order->status);
        $this->assertSame(now()->addMinutes(60)->toAtomString(), $order->gateway_meta['deposit_expires_at']);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->actingAs($order->user)->withSession(['_old_input' => ['provider' => 'qc168']])
            ->get(route('recharge.create'))->assertOk()->assertViewHas('gatewayAvailable', false)
            ->assertSee('value="ydpay"', false)->assertDontSee('value="qc168"', false);
        $apiRequest = Request::create('/api/v1/recharge');
        $apiRequest->setUserResolver(fn () => $order->user);
        $response = app(RechargeController::class)->index($apiRequest);
        $this->assertSame(['ydpay'], collect($response->getData(true)['data']['deposit_methods'])->pluck('provider')->filter()->values()->all());
    }

    public function test_missing_or_invalid_proxy_blocks_approval_and_outbound_requests(): void
    {
        [$request] = $this->payout(false);
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        Gate::before(fn () => true);
        foreach ([null, '', 'not-a-url', 'ftp://proxy.example:3128', "http://proxy.example:3128\r\n", 'http://proxy.example:0',
            'http://proxy.example:3128/path', 'http://proxy.example:3128?direct=true', 'http://proxy.example:3128#fragment'] as $proxy) {
            config(['third_party.outbound_proxy' => $proxy]);
            $this->assertFalse(app(YdPayGateway::class)->isAvailable());
            try {
                app(YdPayWithdrawalService::class)->approve($request, $admin);
                $this->fail('Invalid proxy must block approval.');
            } catch (\RuntimeException) {
                $this->assertSame('pending', $request->fresh()->status);
            }
            try {
                app(YdPayGateway::class)->query('123456789', 'withdraw');
                $this->fail('Invalid proxy must block outbound HTTP.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('YDPAY requires a valid THIRD_PARTY_OUTBOUND_PROXY URL.', $exception->getMessage());
            }
        }
        $this->assertSame(0, $request->payoutAttempts()->count());
        Http::assertNothingSent();
    }

    public function test_transport_uses_proxy_for_both_businesses_and_never_retries_directly(): void
    {
        $proxy = 'http://synthetic-user:synthetic-password@proxy.example:3128';
        config(['third_party.outbound_proxy' => $proxy]);
        $calls = [];
        Http::fake(function ($request, $options) use ($proxy, &$calls) {
            $calls[] = $options;
            throw new ConnectionException('Synthetic failure at '.$proxy);
        });
        foreach (['deposit', 'withdraw'] as $business) {
            try {
                app(YdPayGateway::class)->query('123456789', $business);
                $this->fail('Proxy failure must be reported.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('YDPAY transport failed; query the original order through the configured proxy.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
        $this->assertCount(2, $calls);
        foreach ($calls as $options) {
            $this->assertSame($proxy, $options['proxy']);
            $this->assertTrue($options['verify']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertFalse($options['http_errors']);
        }
    }

    public function test_deposit_callback_query_preserves_values_and_credits_only_once(): void
    {
        $order = $this->deposit();
        $payload = $this->signed(['mchId' => '502002001', 'gatewayId' => '19', 'mchOrderNo' => $order->merchant_order_id,
            'payOrderId' => '123456789012345', 'amount' => '5000000', 'income' => '5000000',
            'status' => '2', 'backType' => '2', 'reqTime' => '20261006120000', 'extraField' => ' preserve spaces ']);
        $failed = $this->signed([...$payload, 'status' => '-1', 'income' => '0']);
        $this->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($failed))->assertOk()->assertContent('success');
        $this->assertSame('failed', $order->fresh()->gateway_payment_status);
        $this->assertSame(0, WalletTransaction::query()->count());
        $url = '/payment-gateway/ydpay/deposit/callback?'.http_build_query($payload);
        $this->post($url)->assertOk()->assertContent('success');
        $this->post($url)->assertOk()->assertContent('success');
        $this->assertSame('approved', $order->fresh()->status);
        $this->assertSame('50000.00', Wallet::query()->where('type', Wallet::TYPE_RECHARGE)->firstOrFail()->balance);
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_wrong_amount_signature_ip_and_browser_return_cannot_credit(): void
    {
        $order = $this->deposit();
        $payload = ['mchId' => '502002001', 'gatewayId' => '19', 'mchOrderNo' => $order->merchant_order_id,
            'payOrderId' => '123456789012345', 'amount' => '5000000', 'income' => '5000000', 'status' => '2', 'backType' => '2'];
        foreach ([['amount' => '50000'], ['income' => '0'], ['backType' => '1'], ['mchId' => 'other'], ['gatewayId' => '20'], ['sandbox' => '1']] as $invalid) {
            $this->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($this->signed(array_merge($payload, $invalid))))->assertStatus(422);
        }
        $signed = $this->signed($payload);
        $signed['sign'] = str_repeat('0', 32);
        $this->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($signed))->assertStatus(422);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($this->signed($payload)))->assertStatus(422);
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_payout_consumes_full_reserve_once_without_second_debit(): void
    {
        [$request, $attempt] = $this->payout();
        $payload = $this->payoutPayload($attempt->merchant_order_id, '2');
        $url = '/payment-gateway/ydpay/withdraw/callback?'.http_build_query($payload);
        $this->post($url)->assertOk()->assertContent('success');
        $this->post($url)->assertOk()->assertContent('success');
        $this->assertSame('completed', $request->fresh()->payout_status);
        $wallet = Wallet::query()->where('type', Wallet::TYPE_WITHDRAWABLE)->firstOrFail();
        $this->assertSame('18455.00', $wallet->balance);
        $this->assertSame('120000.00', $wallet->locked_balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(1, PaymentGatewayEvent::query()->where('event_type', 'withdrawal.gateway_completed')->count());
    }

    public function test_cancelled_failure_stays_cancelled_and_late_success_requires_review(): void
    {
        [$request, $attempt] = $this->payout();
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        Gate::before(fn () => true);
        $failure = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '3'), 'retCode' => '0']);
        Http::fake(['gateway.example/*' => Http::response($failure)]);
        // Exercise the same provider routing used by the existing Filament Cancel action.
        $router = app(Qc168WithdrawalPayoutService::class);
        $router->cancel($request, $admin, 'Verified YDPAY failure');
        $wallet = Wallet::query()->where('type', Wallet::TYPE_WITHDRAWABLE)->firstOrFail();
        $this->assertSame('318455.00', $wallet->balance);
        $this->assertSame('120000.00', $wallet->locked_balance);
        $service = app(YdPayWithdrawalService::class);
        $service->process($this->payoutPayload($attempt->merchant_order_id, '3'), 'callback');
        $this->assertSame('cancelled', $request->fresh()->payout_status);
        $this->assertFalse($request->fresh()->canCancelPayout());
        try {
            $router->cancel($request->fresh(), $admin, 'Duplicate cancellation');
            $this->fail('Second cancellation must not refund.');
        } catch (\RuntimeException) {
            $this->assertSame('318455.00', $wallet->fresh()->balance);
            $this->assertSame('120000.00', $wallet->fresh()->locked_balance);
        }
        $service->process($this->payoutPayload($attempt->merchant_order_id, '2'), 'callback');
        $this->assertSame('refund_review', $request->fresh()->payout_status);
        $this->assertSame('completed', $request->fresh()->gateway_payment_status);
        $this->assertSame('provider_completed_after_cancel', $request->fresh()->gateway_meta['financial_review_reason']);
        $this->assertSame('120000.00', $wallet->fresh()->locked_balance);
        $this->assertSame(1, WalletTransaction::query()->where('type', 'withdraw_gateway_cancelled')->count());
    }

    public function test_a_confirmed_ydpay_return_credits_the_original_debit_to_the_wallet_once(): void
    {
        [$request, $attempt] = $this->paidYdPayWithdrawal();
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        $returned = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '6'), 'retCode' => '0']);
        Http::fake(['gateway.example/api/agentpay/query_order' => Http::response($returned)]);

        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->id])
            ->assertActionVisible('sync_gateway')
            ->assertActionHidden('refund_ydpay_returned_payout');
        $service->sync($request, 'filament', $admin);
        $this->assertSame('refund_review', $request->fresh()->payout_status);
        $this->assertFalse(WithdrawRequest::query()->withReservedFunds()->whereKey($request->id)->exists());
        $this->assertSame(1, WalletTransaction::query()->count());

        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->id])
            ->assertActionVisible('refund_ydpay_returned_payout')
            ->callAction('refund_ydpay_returned_payout', ['reason' => 'Provider confirmed the bank return'])
            ->assertHasNoActionErrors()
            ->assertActionHidden('refund_ydpay_returned_payout');

        $refund = WalletTransaction::query()->where('type', 'withdraw_ydpay_returned_refund')->sole();
        $this->assertSame('300000.00', $refund->amount);
        $this->assertSame('credit', $refund->direction);
        $this->assertSame('withdraw_ydpay_returned_refund:'.$request->id, $refund->idempotency_key);
        $this->assertSame($request->id, $refund->reference_id);
        $evidence = PaymentGatewayEvent::query()->findOrFail($refund->meta['provider_return_event_id']);
        $this->assertTrue($evidence->signature_valid);
        $this->assertSame('6', (string) $evidence->payload['status']);
        $this->assertSame($admin->id, $refund->meta['admin_user_id']);
        $this->assertSame('completed', $attempt->fresh()->gateway_status);
        $this->assertSame('refunded', $request->fresh()->payout_status);

        $this->assertSame('refunded', $service->process($this->payoutPayload($attempt->merchant_order_id, '2'), 'callback'));
        try {
            $service->refundReturnedPayout($request, $admin, 'Repeated action');
            $this->fail('A refunded withdrawal must reject another credit.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(__('ydpay.returned_payout_refund_unavailable'), $exception->getMessage());
        }
        $wallet = Wallet::query()->sole();
        $this->assertSame('318455.00', $wallet->balance);
        $this->assertSame('120000.00', $wallet->locked_balance);
        $this->assertSame(2, WalletTransaction::query()->count());
        $this->assertSame(1, PaymentGatewayEvent::query()->where('event_type', 'ydpay.payout.wallet_refunded')->count());
        $this->assertSame(1, PaymentGatewayEvent::query()->where('event_type', 'withdrawal.gateway_completed')->count());
        Http::assertSentCount(2);
    }

    public function test_manual_ydpay_return_saves_downloadable_proof_and_refunds_once_while_provider_status_is_paid(): void
    {
        [$request, $attempt] = $this->paidYdPayWithdrawal();
        $admin = AdminUser::query()->create(['username' => 'finance-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        $admin->givePermissionTo([
            Permission::findOrCreate('View:WithdrawRequest', 'admin'),
            Permission::findOrCreate('ViewAny:WithdrawRequest', 'admin'),
            Permission::findByName('ConfirmYdPayReturn:Withdrawal', 'admin'),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        $paid = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '2'), 'retCode' => '0']);
        Http::fake(['gateway.example/api/agentpay/query_order' => Http::response($paid)]);
        $form = $this->manualReturnForm($attempt->gateway_order_uid);
        $file = $form['proof_file'];
        unset($form['proof_file']);

        $this->assertTrue(Gate::forUser($admin)->allows('confirmYdPayReturn', $request));
        Livewire::test(ListWithdrawRequests::class)
            ->assertActionVisible(TestAction::make('confirm_ydpay_return')->table($request))
            ->assertSee(__('ydpay.manual_return_action'));
        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->id])
            ->assertStatus(200)
            ->assertActionVisible('confirm_ydpay_return')
            ->assertActionHidden('refund_ydpay_returned_payout')
            ->mountAction('confirm_ydpay_return')
            ->setActionData($form)
            ->set('mountedActions.0.data.proof_file', $file)
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionHidden('confirm_ydpay_return')
            ->assertActionVisible('download_ydpay_return_evidence');

        $proof = $request->ydpayPayoutReturnEvidence()->sole();
        $this->assertSame('RETURN-001', $proof->return_reference);
        $this->assertSame('279000.00', $proof->returned_amount);
        $this->assertSame(hash('sha256', $file->get()), $proof->document_sha256);
        $this->get(route('admin.withdraw-requests.ydpay-return-evidence', $request))
            ->assertDownload('ydpay-return-'.$request->id.'.pdf')->assertContent($file->get());

        $refund = WalletTransaction::query()->where('type', 'withdraw_ydpay_returned_refund')->sole();
        $this->assertSame('300000.00', $refund->amount);
        $this->assertSame('withdraw_ydpay_returned_refund:'.$request->id, $refund->idempotency_key);
        $audit = PaymentGatewayEvent::query()->where('event_type', 'ydpay.payout.wallet_refunded')->sole();
        $this->assertSame($admin->id, $audit->payload['admin_user_id']);
        $this->assertSame($proof->id, $audit->payload['manual_return_evidence_id']);
        $this->assertSame($attempt->gateway_order_uid, $audit->payload['provider_order_id']);
        $query = PaymentGatewayEvent::query()->findOrFail($audit->payload['provider_query_event_id']);
        $this->assertTrue($query->signature_valid);
        $this->assertSame('2', $query->payload['status']);
        $service = app(YdPayWithdrawalService::class);
        $this->assertSame('refunded', $service->process($this->signed([...$paid, 'status' => '6']), 'sync'));
        $this->assertSame('refunded', $request->fresh()->payout_status);
        $this->assertSame('completed', $request->fresh()->gateway_payment_status);
        $this->assertSame('2', $request->fresh()->gateway_meta['ydpay_status']);
        $this->assertSame('completed', $attempt->fresh()->gateway_status);
        $this->assertSame('318455.00', Wallet::query()->sole()->balance);
        $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);

        try {
            $service->confirmReturnAndRefund($request, $admin, $this->manualReturnForm($attempt->gateway_order_uid));
            $this->fail('A refunded withdrawal must reject another credit.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(__('ydpay.returned_payout_refund_unavailable'), $exception->getMessage());
        }
        $this->assertSame(2, WalletTransaction::query()->count());
        Http::assertSentCount(1);
    }

    public function test_manual_ydpay_return_rejects_mismatched_evidence_and_reused_receipts(): void
    {
        [$first, $firstAttempt] = $this->paidYdPayWithdrawal();
        [$second, $secondAttempt] = $this->paidYdPayWithdrawal(order: '20261109003');
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        Http::fake(function ($http) {
            $this->assertStringEndsWith('/api/agentpay/query_order', $http->url());

            return Http::response($this->signed([...$this->payoutPayload($http['mchOrderNo'], '2'), 'retCode' => '0']));
        });
        $service->confirmReturnAndRefund($first, $admin, $this->manualReturnForm($firstAttempt->gateway_order_uid));
        $form = $this->manualReturnForm($secondAttempt->gateway_order_uid);
        foreach ([
            ['proof_file', ['proof_file' => UploadedFile::fake()->createWithContent('invalid.txt', 'Not a receipt')]],
            ['provider_order_id', ['provider_order_id' => $firstAttempt->gateway_order_uid]],
            ['returned_amount', ['returned_amount' => '300000.00']],
            ['return_reference', ['return_reference' => 'RETURN-001', 'proof_file' => UploadedFile::fake()->createWithContent('other.pdf', "%PDF-1.4\nOther document\n%%EOF")]],
            ['return_reference', ['return_reference' => 'RETURN-002']],
        ] as [$field, $overrides]) {
            try {
                $service->confirmReturnAndRefund($second, $admin, [...$form, ...$overrides]);
                $this->fail('Invalid manual return evidence must block the wallet credit.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertSame('completed', $second->fresh()->payout_status);
        $this->assertFalse($second->ydpayPayoutReturnEvidence()->exists());
        $this->assertTrue($first->ydpayPayoutReturnEvidence()->exists());
        $this->assertSame('18455.00', Wallet::query()->where('user_id', $second->user_id)->sole()->balance);
        $this->assertSame(1, WalletTransaction::query()->where('type', 'withdraw_ydpay_returned_refund')->count());
    }

    public function test_manual_ydpay_return_requires_its_own_permission_for_refunds_and_downloads(): void
    {
        [$request, $attempt] = $this->paidYdPayWithdrawal();
        $admin = AdminUser::query()->create(['username' => 'sync-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        $admin->givePermissionTo([
            Permission::findOrCreate('View:WithdrawRequest', 'admin'),
            Permission::findOrCreate('ViewAny:WithdrawRequest', 'admin'),
            Permission::findOrCreate('CancelGateway:Withdrawal', 'admin'),
            Permission::findOrCreate('SyncGateway:Withdrawal', 'admin'),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        Livewire::test(ListWithdrawRequests::class)
            ->assertActionHidden(TestAction::make('confirm_ydpay_return')->table($request));
        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->id])->assertStatus(200)->assertActionHidden('confirm_ydpay_return');
        $this->get(route('admin.withdraw-requests.ydpay-return-evidence', $request))->assertForbidden();

        try {
            app(YdPayWithdrawalService::class)->confirmReturnAndRefund($request, $admin, $this->manualReturnForm($attempt->gateway_order_uid));
            $this->fail('Sync and cancel permissions must not grant manual refunds.');
        } catch (AuthorizationException) {
            $this->assertSame(1, WalletTransaction::query()->count());
            Http::assertNothingSent();
        }
    }

    public function test_manual_ydpay_return_allows_all_fields_to_be_blank_and_still_records_the_refund(): void
    {
        [$request, $attempt] = $this->paidYdPayWithdrawal();
        $admin = $this->loginAdmin();
        $paid = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '2'), 'retCode' => '0']);
        Http::fake(['gateway.example/api/agentpay/query_order' => Http::response($paid)]);

        $rowRefundAction = TestAction::make('confirm_ydpay_return')->table($request);
        Livewire::test(ListWithdrawRequests::class)
            ->callAction($rowRefundAction)
            ->assertHasNoActionErrors()
            ->assertActionHidden($rowRefundAction);
        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->id])
            ->assertActionHidden('confirm_ydpay_return')
            ->assertActionHidden('download_ydpay_return_evidence');

        $refund = WalletTransaction::query()->where('type', 'withdraw_ydpay_returned_refund')->sole();
        $evidence = $request->ydpayPayoutReturnEvidence()->sole();
        $this->assertSame('300000.00', $refund->amount);
        $this->assertSame($admin->id, $refund->meta['admin_user_id']);
        $this->assertSame('2', $refund->meta['provider_status_at_refund']);
        $this->assertSame($evidence->id, $refund->meta['manual_return_evidence_id']);
        $this->assertNull($evidence->return_reference);
        $this->assertNull($evidence->document_sha256);
        $this->assertNull($evidence->returned_amount);
        $this->get(route('admin.withdraw-requests.ydpay-return-evidence', $request))->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_manual_ydpay_return_uses_no_credit_if_the_provider_now_reports_a_return(): void
    {
        [$request, $attempt] = $this->paidYdPayWithdrawal();
        $admin = $this->loginAdmin();
        $returned = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '6'), 'retCode' => '0']);
        Http::fake(['gateway.example/api/agentpay/query_order' => Http::response($returned)]);

        try {
            app(YdPayWithdrawalService::class)->confirmReturnAndRefund($request, $admin, $this->manualReturnForm($attempt->gateway_order_uid));
            $this->fail('A signed status 6 must use the existing provider-confirmed refund action.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(__('ydpay.manual_return_requires_paid_status'), $exception->getMessage());
        }
        $this->assertTrue($request->fresh()->canRefundReturnedYdPayPayout());
        $this->assertFalse($request->ydpayPayoutReturnEvidence()->exists());
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    #[DataProvider('returnedPayoutBlockingEvidence')]
    public function test_ydpay_return_refund_requires_fresh_status_and_matching_ledger(string $case): void
    {
        [$request, $attempt] = $this->paidYdPayWithdrawal(withDebit: $case !== 'missing_debit');
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        $returned = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '6'), 'retCode' => '0']);
        $service->process($returned, 'sync');
        if ($case === 'another_paid_attempt') {
            $attempt->update(['attempt_no' => 2]);
            $attempt->replicate()->fill(['merchant_order_id' => 'older-paid-attempt', 'attempt_no' => 1])->save();
        }
        $response = match ($case) {
            'still_paid' => $this->signed([...$returned, 'status' => '2']),
            'wrong_order' => $this->signed([...$returned, 'mchOrderNo' => 'different-order']),
            'wrong_amount' => $this->signed([...$returned, 'amount' => '27600000']),
            'invalid_signature' => [...$returned, 'sign' => str_repeat('0', 32)],
            default => $returned,
        };
        Http::fake(['gateway.example/api/agentpay/query_order' => Http::response($response)]);

        try {
            $service->refundReturnedPayout($request, $admin, 'Return under review');
            $this->fail('Invalid refund evidence must block the wallet credit.');
        } catch (\RuntimeException) {
            $this->assertSame('refund_review', $request->fresh()->payout_status);
            $this->assertSame('18455.00', Wallet::query()->sole()->balance);
            $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);
            $this->assertFalse(WalletTransaction::query()->where('type', 'withdraw_ydpay_returned_refund')->exists());
        }
        Http::assertSentCount(1);
    }

    public static function returnedPayoutBlockingEvidence(): array
    {
        return [['still_paid'], ['wrong_order'], ['wrong_amount'], ['invalid_signature'], ['missing_debit'], ['another_paid_attempt']];
    }

    public function test_cancel_permission_alone_cannot_refund_a_returned_ydpay_payout(): void
    {
        [$request, $attempt] = $this->paidYdPayWithdrawal();
        $admin = AdminUser::query()->create(['username' => 'refund-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        $admin->givePermissionTo(Permission::findOrCreate('CancelGateway:Withdrawal', 'admin'));
        $this->actingAs($admin, 'admin');
        $service = app(YdPayWithdrawalService::class);
        $service->process($this->signed([...$this->payoutPayload($attempt->merchant_order_id, '6'), 'retCode' => '0']), 'sync');

        try {
            $service->refundReturnedPayout($request, $admin, 'Returned payout');
            $this->fail('The sync permission is also required to refund a returned payout.');
        } catch (AuthorizationException) {
            $this->assertSame(1, WalletTransaction::query()->count());
            Http::assertNothingSent();
        }
    }

    public function test_retry_preserves_old_attempt_and_late_old_success_cannot_consume_reserve(): void
    {
        [$request, $attempt] = $this->payout();
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        Gate::before(fn () => true);
        Http::fake(function ($http) use ($attempt) {
            if (str_ends_with($http->url(), '/api/agentpay/apply')) {
                return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012347', 'gatewayId' => 22, 'status' => 1]));
            }
            $original = $http['mchOrderNo'] === $attempt->merchant_order_id;

            return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => $original ? '123456789012346' : '123456789012347',
                'mchOrderNo' => $http['mchOrderNo'], 'amount' => '27900000', 'gatewayId' => '22', 'status' => $original ? '3' : '1']));
        });
        $newAttempt = app(Qc168WithdrawalPayoutService::class)->retry($request, $admin, 'Retry verified final failure');
        $this->assertNotSame($attempt->merchant_order_id, $newAttempt->merchant_order_id);
        $this->assertSame(2, $request->payoutAttempts()->count());
        $this->assertSame('failed', $attempt->fresh()->gateway_status);
        $this->assertSame('processing', $request->fresh()->payout_status);
        app(Qc168WithdrawalPayoutService::class)->sync($request->fresh(), 'filament', $admin);
        $this->assertDatabaseHas('payment_gateway_events', ['event_type' => 'withdrawal.gateway_sync',
            'provider' => 'ydpay', 'actor_admin_user_id' => $admin->id, 'source' => 'filament']);
        app(YdPayWithdrawalService::class)->process($this->payoutPayload($attempt->merchant_order_id, '2'), 'callback');
        $this->assertSame('refund_review', $request->fresh()->payout_status);
        $this->assertSame('420000.00', Wallet::query()->firstOrFail()->locked_balance);
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_ambiguous_payout_submission_is_not_resent(): void
    {
        [$request, $attempt] = $this->payout();
        $this->assertNull(app(YdPayWithdrawalService::class)->dispatch($request));
        $this->assertSame(1, $request->payoutAttempts()->count());
        Http::assertNothingSent();
    }

    public function test_approval_snapshots_delay_and_dispatch_sends_net_amount_and_bank_snapshot(): void
    {
        [$request] = $this->payout(false);
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        Gate::before(fn () => true);
        $service = app(YdPayWithdrawalService::class);
        $service->approve($request, $admin);
        $request->refresh();
        $this->assertEquals(24, $request->reviewed_at->diffInHours($request->gateway_release_at));
        Setting::setValue('ydpay_withdraw_release_hours', 48);
        $this->assertEquals(24, $request->fresh()->gateway_release_delay_hours_snapshot);
        $this->assertNull($service->dispatch($request));
        Http::assertNothingSent();
        $this->travel(25)->hours();
        Http::fake(function ($http) {
            if (str_ends_with($http->url(), '/api/agentpay/apply')) {
                $this->assertSame('27900000', $http['amount']);
                $this->assertSame('44', $http['bankCode']);
                $this->assertSame('00012345678', $http['accountNo']);
                $this->assertArrayNotHasKey('currency', $http->data());

                return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012346', 'gatewayId' => 22, 'status' => 1]));
            }

            return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012346',
                'mchOrderNo' => $http['mchOrderNo'], 'amount' => '27900000', 'gatewayId' => '22', 'status' => '2']));
        });
        $service->dispatch($request);
        $this->assertSame('completed', $request->fresh()->payout_status);
        $this->assertSame('120000.00', Wallet::query()->firstOrFail()->locked_balance);
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_dashboard_settings_require_permission_and_control_gateway_availability(): void
    {
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        $settings = app(YdPaySettings::class);
        try {
            $settings->save(['deposit_enabled' => false, 'withdraw_enabled' => false, 'withdraw_release_hours' => 48, 'deposit_expiry_minutes' => 90], $admin);
            $this->fail('Unauthorized settings must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $admin->givePermissionTo(Permission::findOrCreate('ManagePaymentGateway:Settings', 'admin'));
        $this->assertSame(60, $settings->depositExpiryMinutes());
        $this->assertSame(27300, $settings->depositVndPerUsd());
        $settings->save(['deposit_enabled' => false, 'withdraw_enabled' => false, 'withdraw_release_hours' => 48, 'deposit_expiry_minutes' => 90], $admin);
        $this->assertFalse(app(YdPayGateway::class)->isAvailable());
        $this->assertFalse(app(YdPayGateway::class)->isAvailable('withdraw'));
        $this->assertSame(48, $settings->releaseHours());
        $this->assertSame(90, $settings->depositExpiryMinutes());
        $this->assertDatabaseHas('payment_gateway_events', ['provider' => 'ydpay', 'event_type' => 'ydpay.settings.updated', 'actor_admin_user_id' => $admin->id]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        $form = ['deposit_enabled' => true, 'withdraw_enabled' => false, 'withdraw_release_hours' => 12, 'deposit_expiry_minutes' => 60];
        Livewire::test(Dashboard::class)
            ->assertActionVisible('ydpaySettings')
            ->assertActionHidden('paymentGatewaySettings')
            ->mountAction('ydpaySettings')
            ->assertActionDataSet(['deposit_vnd_per_usd' => 27300])
            ->setActionData([...$form, 'deposit_vnd_per_usd' => 0])
            ->callMountedAction()
            ->assertHasActionErrors(['deposit_vnd_per_usd'])
            ->setActionData([...$form, 'deposit_vnd_per_usd' => 27500])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertTrue(app(YdPayGateway::class)->isAvailable());
        $this->assertSame(12, $settings->releaseHours());
        $this->assertSame(60, $settings->depositExpiryMinutes());
        $this->assertSame(27500, $settings->depositVndPerUsd());
        $event = PaymentGatewayEvent::query()->where('event_type', 'ydpay.settings.updated')->latest('id')->firstOrFail();
        $this->assertEquals(27500, $event->payload['new']['deposit_vnd_per_usd']);
        $this->assertSame(27300, $event->payload['old']['deposit_vnd_per_usd']);
    }

    public function test_dashboard_uses_the_rate_saved_when_each_ydpay_deposit_is_confirmed(): void
    {
        $this->freezeTime();
        $paid = $this->deposit();
        $paid->forceFill(['created_at' => now()->subDay()])->save();
        $waiting = $paid->replicate()->fill(['merchant_order_id' => 'test-dashboard-second']);
        $waiting->save();
        $service = app(YdPayRechargeService::class);
        $service->process($this->depositPayload($paid, '2'), 'sync');
        $this->assertSame(27300, $paid->refresh()->ydpay_deposit_vnd_per_usd);
        $this->assertNull($waiting->fresh()->ydpay_deposit_vnd_per_usd);

        Setting::setValue('ydpay_deposit_vnd_per_usd', 30000);
        $service->process($this->depositPayload($waiting, '2'), 'sync');
        $this->assertSame(30000, $waiting->fresh()->ydpay_deposit_vnd_per_usd);
        $service->process($this->depositPayload($paid, '3'), 'sync');
        $this->assertSame(27300, $paid->fresh()->ydpay_deposit_vnd_per_usd);
        $this->assertSame(2, WalletTransaction::query()->where('type', 'recharge_approved')->count());

        $virtualUser = User::query()->create(['name' => 'Virtual User', 'username' => 'virtual_user',
            'password' => bcrypt('password'), 'status' => 'active', 'is_virtual' => true]);
        $outOfScopeUser = User::query()->create(['name' => 'Other User', 'username' => 'other_user',
            'password' => bcrypt('password'), 'status' => 'active']);
        foreach ([
            ['gateway_completed_at' => now()->subDay()],
            ['status' => 'pending', 'gateway_payment_status' => 'expired', 'gateway_completed_at' => null],
            ['gateway_payment_status' => 'refund_review'],
            ['deposit_method' => 'manual', 'gateway_provider' => null],
            ['gateway_provider' => 'qc168'],
            ['user_id' => $virtualUser->id],
            ['user_id' => $outOfScopeUser->id],
        ] as $index => $attributes) {
            $paid->replicate()->fill(['merchant_order_id' => 'test-dashboard-'.($index + 1), ...$attributes])->save();
        }

        $day = now()->toDateString();
        $filters = ['startDate' => $day, 'endDate' => $day];
        $this->assertSame(['vnd' => 100000.0, 'usd' => 3.50], app(CafeDashboardMetricsService::class)->ydpayCompletedRechargeTotals(
            DashboardFilterData::fromFilamentFilters($filters),
            [$paid->user_id],
        ));
        $this->loginAdmin();
        app()->setLocale('en');
        $widget = Livewire::withoutLazyLoading()->test(PlatformOverviewStats::class, ['pageFilters' => $filters])
            ->assertSee('YDPAY deposits in USD (estimated)')
            ->assertSee('150,000.00 VND received')
            ->assertSee('USD 5.33');

        Setting::setValue('ydpay_deposit_vnd_per_usd', 32000);
        $widget->call('$refresh')
            ->assertSee('150,000.00 VND received')
            ->assertSee('USD 5.33');
    }

    public function test_existing_ydpay_deposit_rates_are_backfilled_from_the_setting_audit(): void
    {
        $this->freezeTime();
        $migration = require database_path('migrations/2026_11_23_000001_snapshot_ydpay_deposit_exchange_rates.php');
        $migration->down();

        $early = $this->deposit();
        $early->update(['status' => 'approved', 'gateway_payment_status' => 'completed', 'gateway_completed_at' => now()->subHour()]);
        $before = $early->replicate()->fill(['merchant_order_id' => 'same-second-before', 'gateway_completed_at' => now()]);
        $before->save();
        $recorder = app(PaymentGatewayEventRecorder::class);
        $recorder->recordRecharge('ydpay.deposit.completed', $before);

        // The settings audit did not always include an exchange rate.
        PaymentGatewayEvent::query()->create([
            'provider' => 'ydpay', 'event_type' => 'ydpay.settings.updated', 'source' => 'filament',
            'received_at' => now()->subHour(), 'processed_at' => now()->subHour(),
            'payload' => ['new' => ['deposit_enabled' => true]],
        ]);
        $settings = app(YdPaySettings::class);
        $admin = $this->loginAdmin();
        $settings->save([...$settings->formData(), 'deposit_vnd_per_usd' => 28000], $admin);

        $after = $before->replicate()->fill(['merchant_order_id' => 'same-second-after']);
        $after->save();
        $recorder->recordRecharge('ydpay.deposit.completed', $after);
        $this->travel(1)->minutes();
        $settings->save([...$settings->formData(), 'deposit_vnd_per_usd' => 30000], $admin);
        $latest = $before->replicate()->fill(['merchant_order_id' => 'after-second-change', 'gateway_completed_at' => now()]);
        $latest->save();
        $pending = $before->replicate()->fill(['merchant_order_id' => 'still-pending',
            'status' => 'pending', 'gateway_payment_status' => 'pending', 'gateway_completed_at' => null]);
        $pending->save();

        $migration->up();

        $this->assertSame(27300, $early->fresh()->ydpay_deposit_vnd_per_usd);
        $this->assertSame(27300, $before->fresh()->ydpay_deposit_vnd_per_usd);
        $this->assertSame(28000, $after->fresh()->ydpay_deposit_vnd_per_usd);
        $this->assertSame(30000, $latest->fresh()->ydpay_deposit_vnd_per_usd);
        $this->assertNull($pending->fresh()->ydpay_deposit_vnd_per_usd);
    }

    public function test_disabled_withdrawal_blocks_approval_in_backend(): void
    {
        [$request] = $this->payout(false);
        Setting::setValue('ydpay_withdraw_enabled', false);
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        Gate::before(fn () => true);
        try {
            app(YdPayWithdrawalService::class)->approve($request, $admin);
            $this->fail('Disabled withdrawals must not be approved.');
        } catch (\RuntimeException) {
            $this->assertSame('pending', $request->fresh()->status);
            $this->assertSame(0, $request->payoutAttempts()->count());
        }
        Http::assertNothingSent();
    }

    #[DataProvider('depositStates')]
    public function test_every_deposit_query_status_has_ydpay_semantics(string $status, string $state, bool $paid): void
    {
        $order = $this->deposit();
        $result = app(YdPayRechargeService::class)->process($this->depositPayload($order, $status), 'sync');
        $this->assertSame($state, $result);
        $this->assertSame($state, $order->fresh()->gateway_payment_status);
        $this->assertSame($status, $order->fresh()->gateway_meta['ydpay_status']);
        $this->assertSame($paid, $order->fresh()->isPaymentConfirmed());
        $this->assertSame($paid ? 1 : 0, WalletTransaction::query()->count());
        $this->assertSame($status === '4', $order->fresh()->requiresGatewayReview());
    }

    public static function depositStates(): array
    {
        return [['0', 'processing', false], ['1', 'pending', false], ['2', 'completed', true],
            ['3', 'completed', true], ['4', 'refund_review', false], ['-1', 'failed', false], ['-2', 'closed', false]];
    }

    public function test_deposit_paid_query_and_callback_duplicates_cannot_double_credit_or_regress(): void
    {
        $order = $this->deposit();
        $service = app(YdPayRechargeService::class);
        foreach (['0', '1', '2', '3', '-1', '-2', '1'] as $status) {
            $service->process($this->depositPayload($order, $status), 'sync');
        }
        $this->assertSame('completed', $order->fresh()->gateway_payment_status);
        $this->assertSame(1, WalletTransaction::query()->count());
        $this->assertSame('50000.00', Wallet::query()->sole()->balance);
    }

    #[DataProvider('refundHistories')]
    public function test_refund_requires_review_without_automatic_credit_or_clawback(bool $paidFirst): void
    {
        $order = $this->deposit();
        $service = app(YdPayRechargeService::class);
        if ($paidFirst) {
            $service->process($this->depositPayload($order, '2'), 'sync');
        }
        $service->process($this->depositPayload($order, '4'), 'sync');
        $service->process($this->depositPayload($order, '2'), 'sync');
        $this->assertSame('refund_review', $order->fresh()->gateway_payment_status);
        $this->assertFalse($order->fresh()->isPaymentConfirmed());
        $this->assertSame($paidFirst ? 1 : 0, WalletTransaction::query()->count());
        $this->actingAs($order->user)->getJson(route('recharge.gateway.status', $order))
            ->assertOk()->assertJsonPath('payment_confirmed', false)->assertJsonPath('requires_review', true);
    }

    public static function refundHistories(): array
    {
        return [[true], [false]];
    }

    public function test_closed_deposit_cannot_regress_to_unpaid_processing_and_manual_approval_is_blocked(): void
    {
        $order = $this->deposit();
        $service = app(YdPayRechargeService::class);
        foreach (['-2', '0', '1'] as $state) {
            $service->process($this->depositPayload($order, $state), 'sync');
        }
        $this->assertSame('closed', $order->fresh()->gateway_payment_status);
        try {
            app(RechargeApprovalService::class)->approve($order, null);
            $this->fail('An unpaid YDPAY deposit cannot be approved locally.');
        } catch (\RuntimeException) {
            $this->assertSame('pending', $order->fresh()->status);
            $this->assertSame(0, WalletTransaction::query()->count());
        }
    }

    public function test_callback_requires_paid_income_and_rejects_query_only_statuses(): void
    {
        $order = $this->deposit();
        $base = [...$this->depositPayload($order, '2'), 'backType' => '2'];
        foreach ([[], ['income' => '4999999'], ['status' => '3', 'income' => '5000000'],
            ['status' => '4'], ['status' => '0'], ['status' => 'completed']] as $changes) {
            $this->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($this->signed([...$base, ...$changes])))
                ->assertStatus(422);
        }
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_query_requires_currency_success_code_and_original_requested_identity(): void
    {
        $order = $this->deposit();
        $base = $this->depositPayload($order, '2');
        foreach ([['currency' => null], ['currency' => 'USD'], ['retCode' => null], ['retCode' => '9999']] as $changes) {
            try {
                app(YdPayRechargeService::class)->process($this->signed([...$base, ...$changes]), 'sync');
                $this->fail('Mismatched query evidence must be rejected.');
            } catch (\RuntimeException) {
                $this->assertSame(0, WalletTransaction::query()->count());
            }
        }
        Http::fake(['gateway.example/api/pay/query_order' => Http::response($this->signed([...$base, 'mchOrderNo' => 'different-order']))]);
        $this->expectExceptionMessage('YDPAY query returned a different deposit order.');
        app(YdPayRechargeService::class)->sync($order);
    }

    public function test_deposit_sync_and_scheduler_route_only_to_ydpay(): void
    {
        $order = $this->deposit();
        Http::fake(['gateway.example/api/pay/query_order' => Http::response($this->depositPayload($order, '1'))]);
        app(Qc168CallbackService::class)->sync($order);
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($http) => str_ends_with($http->url(), '/api/pay/query_order')
            && $http['mchOrderNo'] === $order->merchant_order_id && $http['executeNotify'] === 'false');
        $this->assertSame('pending', $order->fresh()->gateway_payment_status);
        $this->assertNotNull($order->fresh()->gateway_last_synced_at);
        $order->update(['gateway_provider' => 'unknown']);
        $this->assertFalse(app(Qc168CallbackService::class)->sync($order)['accepted']);
        Http::assertSentCount(2);
    }

    public function test_unpaid_deposit_expires_at_sixty_minutes_once_and_is_visible_as_expired(): void
    {
        $this->freezeTime();
        $order = $this->deposit();
        $order->update(['gateway_payment_url' => 'https://cashier.example/pay']);
        $manual = RechargeRequest::query()->create(['user_id' => $order->user_id, 'amount' => '50000.00',
            'deposit_method' => RechargeRequest::METHOD_MANUAL, 'status' => 'pending']);
        Http::fake(['gateway.example/api/pay/query_order' => Http::response($this->depositPayload($order, '1'))]);
        $this->travel(59)->minutes();
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->assertFalse($order->fresh()->isGatewayExpired());
        $this->assertSame('2', RechargeRequestResource::getNavigationBadge());
        $this->travel(1)->minutes();
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->assertTrue($order->fresh()->isGatewayExpired());
        $this->assertSame('1', $order->fresh()->gateway_meta['ydpay_status']);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('1', RechargeRequestResource::getNavigationBadge());
        $this->assertSame(now()->toAtomString(), $order->fresh()->gateway_meta['deposit_expired_at']);
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        app(YdPayRechargeService::class)->process($this->depositPayload($order, '0'), 'sync');
        $this->assertTrue($order->fresh()->isGatewayExpired());
        $this->assertSame(1, PaymentGatewayEvent::query()->where('event_type', 'ydpay.deposit.expired')->count());
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, Wallet::query()->count());
        app()->setLocale('en');
        $this->actingAs($order->user)->getJson(route('recharge.gateway.status', $order))
            ->assertOk()->assertJsonPath('gateway_status', 'expired')->assertJsonPath('payment_confirmed', false)
            ->assertJsonPath('gateway_status_label', 'Expired locally (unpaid)');
        $this->get(route('recharge.gateway.return', $order))->assertOk()->assertSee(__('ydpay.deposit_expired_help'));
        $this->assertNull(ApiFormatter::rechargeRequest($order->fresh())['payment_url']);
        $this->loginAdmin();
        $waiting = $order->replicate()->fill(['merchant_order_id' => '20261109003',
            'gateway_payment_status' => 'pending', 'gateway_order_uid' => null, 'gateway_meta' => null]);
        $waiting->save();
        Livewire::test(ListRechargeRequests::class)
            ->assertSee('Expired locally (unpaid)')
            ->assertCanSeeTableRecords([$order, $manual, $waiting])
            ->filterTable('status', 'pending')
            ->assertCanSeeTableRecords([$manual, $waiting])
            ->assertCanNotSeeTableRecords([$order])
            ->filterTable('status', 'expired')
            ->assertCanSeeTableRecords([$order])
            ->assertCanNotSeeTableRecords([$manual, $waiting]);
        Livewire::test(ViewRechargeRequest::class, ['record' => $order->getRouteKey()])->assertSee('Expired locally (unpaid)');
    }

    public function test_missing_deposit_creation_leaves_pending_queue_at_its_deadline_and_can_still_settle_once(): void
    {
        $this->freezeTime();
        $order = $this->deposit();
        $order->update(['gateway_payment_status' => 'create_pending',
            'gateway_meta' => ['deposit_expires_at' => now()->addMinutes(90)->toAtomString()]]);
        $manual = RechargeRequest::create(['user_id' => $order->user_id, 'deposit_method' => 'manual',
            'amount' => '10000.00', 'status' => 'pending']);
        $missing = ['retCode' => '9999', 'retMsg' => '支付订单不存在'];
        $paid = $this->depositPayload($order, '2');
        Http::fake(['gateway.example/api/pay/query_order' => Http::sequence()
            ->push($missing)->push($missing)->push($missing)->push($paid)]);
        $this->travel(89)->minutes();
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->assertSame('2', RechargeRequestResource::getNavigationBadge());
        $poller = Livewire::test('admin-pending-request-poller')->assertSet('lastRechargeCount', 2);
        $this->travel(1)->minute();
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->assertSame('1', RechargeRequestResource::getNavigationBadge());
        $poller->call('poll')->assertSet('lastRechargeCount', 1)->assertDispatched('refresh-sidebar')
            ->assertNotDispatched('admin-request-alert');
        $timeout = now()->toAtomString();
        $this->travel(1)->minute();
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $order->refresh();
        $this->assertSame($timeout, $order->gateway_meta['deposit_creation_timed_out_at']);
        $this->assertSame('pending', $order->status);
        $this->assertSame('create_pending', $order->gateway_payment_status);
        $this->assertFalse($order->isGatewayExpired());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $metrics = app(CafeDashboardMetricsService::class)->requestOverview(
            DashboardFilterData::fromFilamentFilters(['startDate' => $order->created_at->toDateString()]), [$order->user_id],
        );
        $this->assertSame(1, $metrics['pending_recharge_count']);
        $this->assertEquals(10000, $metrics['pending_recharge_amount']);
        $this->loginAdmin();
        Livewire::test(ListRechargeRequests::class)
            ->filterTable('status', 'pending')
            ->assertCanSeeTableRecords([$manual])->assertCanNotSeeTableRecords([$order])
            ->filterTable('status', 'create_timeout')
            ->assertCanSeeTableRecords([$order])->assertCanNotSeeTableRecords([$manual])
            ->assertSee(__('ydpay.deposit_statuses.create_timeout'));

        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $callback = $this->signed([...$paid, 'backType' => '2', 'income' => '5000000']);
        $this->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($callback))->assertOk();
        $this->assertTrue($order->fresh()->isPaymentConfirmed());
        $this->assertSame('50000.00', Wallet::query()->sole()->balance);
        $this->assertDatabaseCount('wallet_transactions', 1);
        Livewire::test(ListRechargeRequests::class)->filterTable('status', 'create_timeout')
            ->assertCanNotSeeTableRecords([$order]);
    }

    public function test_creation_timeout_requires_a_missing_order_query_without_payment_evidence(): void
    {
        $order = $this->deposit();
        $order->forceFill(['created_at' => now()->subHours(2), 'gateway_payment_status' => 'create_pending'])->save();
        $missing = ['retCode' => '9999', 'retMsg' => '支付订单不存在'];
        Http::fake(['gateway.example/api/pay/query_order' => Http::sequence()
            ->push($missing, 500)->push(['retCode' => '9999', 'retMsg' => '服务不可用'])
            ->push($missing)->push($missing)->push($missing)->push($missing)]);
        foreach ([[], [], ['gateway_order_uid' => '123'], ['gateway_order_uid' => null, 'gateway_payment_status' => 'pending'],
            ['gateway_payment_status' => 'refund_review']] as $values) {
            $order->refresh()->update($values);
            $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
            $this->assertSame('1', RechargeRequestResource::getNavigationBadge());
        }
        $order->update(['gateway_payment_status' => 'create_pending']);
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->assertSame('0', RechargeRequestResource::getNavigationBadge());
        $this->assertDatabaseCount('wallet_transactions', 0);

        // A late provider update can close the order or put it back into financial review.
        $service = app(YdPayRechargeService::class);
        $service->process($this->depositPayload($order, '-2'), 'sync');
        $this->assertSame('0', RechargeRequestResource::getNavigationBadge());
        $service->process($this->depositPayload($order, '4'), 'sync');
        $this->assertSame('1', RechargeRequestResource::getNavigationBadge());
        $this->assertFalse($order->fresh()->isCreationTimedOut());
    }

    public function test_deposit_expiry_uses_the_creation_setting_snapshot(): void
    {
        $this->freezeTime();
        Setting::setValue('ydpay_deposit_expiry_minutes', 90);
        Http::fake(['gateway.example/api/pay/create_order' => Http::response($this->signed([
            'retCode' => '0', 'payOrderId' => '123456789012345', 'payJumpUrl' => 'https://cashier.example/pay',
        ]))]);
        $order = app(YdPayRechargeService::class)->create($this->user(), '50000.00');
        $this->assertSame(now()->addMinutes(90)->toAtomString(), $order->gateway_meta['deposit_expires_at']);
        Setting::setValue('ydpay_deposit_expiry_minutes', 60);
        $this->travel(61)->minutes();
        $service = app(YdPayRechargeService::class);
        $this->assertSame('pending', $service->process($this->depositPayload($order, '1'), 'sync'));
        $this->travel(29)->minutes();
        $this->assertSame('expired', $service->process($this->depositPayload($order, '1'), 'sync'));
    }

    #[DataProvider('invalidExpiryQueries')]
    public function test_expiry_requires_a_successful_verified_query(string $error): void
    {
        $order = $this->deposit();
        $order->forceFill(['created_at' => now()->subHours(2), 'gateway_payment_status' => 'pending'])->save();
        $payload = $this->depositPayload($order, '1');
        if ($error === 'signature') {
            $payload['sign'] = 'INVALID';
        } elseif ($error === 'amount') {
            $payload = $this->signed([...$payload, 'amount' => '1']);
        } elseif ($error === 'order') {
            $payload = $this->signed([...$payload, 'mchOrderNo' => 'wrong-order']);
        }
        Http::fake(['gateway.example/api/pay/query_order' => fn () => $error === 'transport'
            ? throw new ConnectionException('Query unavailable') : Http::response($payload)]);
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->assertSame('pending', $order->fresh()->gateway_payment_status);
        $this->assertSame(0, PaymentGatewayEvent::query()->where('event_type', 'ydpay.deposit.expired')->count());
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public static function invalidExpiryQueries(): array
    {
        return [['transport'], ['signature'], ['amount'], ['order']];
    }

    #[DataProvider('latePaymentSources')]
    public function test_expired_deposit_late_payment_is_reconciled_exactly_once(bool $callbackFirst): void
    {
        $order = $this->deposit();
        $order->forceFill(['created_at' => now()->subHours(2)])->save();
        $service = app(YdPayRechargeService::class);
        $this->assertSame('expired', $service->process($this->depositPayload($order, '1'), 'sync'));
        $callback = $this->signed([...$this->depositPayload($order, '2'), 'backType' => '2', 'income' => '5000000']);
        Http::fake(['gateway.example/api/pay/query_order' => Http::response($this->depositPayload($order, '2'))]);
        if ($callbackFirst) {
            $this->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($callback))->assertOk();
        }
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->post('/payment-gateway/ydpay/deposit/callback?'.http_build_query($callback))->assertOk();
        $service->process($this->depositPayload($order, '3'), 'sync');
        // A stale unpaid response after the paid callback must not expire the order again.
        $service->process($this->depositPayload($order, '1'), 'sync');
        $this->assertSame('completed', $order->fresh()->gateway_payment_status);
        $this->assertTrue($order->fresh()->isPaymentConfirmed());
        $this->assertNotNull($order->fresh()->gateway_meta['deposit_expired_at']);
        $this->assertSame(1, WalletTransaction::query()->count());
        $this->assertSame('50000.00', Wallet::query()->sole()->balance);
        $this->assertSame(1, PaymentGatewayEvent::query()->where('event_type', 'ydpay.deposit.expired')->count());
    }

    public static function latePaymentSources(): array
    {
        return ['callback first' => [true], 'query first' => [false]];
    }

    #[DataProvider('depositStates')]
    public function test_overdue_deposit_only_expires_for_verified_unpaid_provider_states(string $status, string $state, bool $paid): void
    {
        $order = $this->deposit();
        $order->forceFill(['created_at' => now()->subHours(2)])->save();
        $result = app(YdPayRechargeService::class)->process($this->depositPayload($order, $status), 'sync');
        $this->assertSame(in_array($status, ['0', '1'], true) ? 'expired' : $state, $result);
        $this->assertSame($paid, $order->fresh()->isPaymentConfirmed());
        $this->assertSame($paid ? 1 : 0, WalletTransaction::query()->count());
    }

    public function test_expiry_setting_validation_rejects_invalid_durations_without_saving(): void
    {
        $admin = $this->loginAdmin();
        $settings = app(YdPaySettings::class);
        foreach ([0, 1441, 1.5, null] as $minutes) {
            try {
                $settings->save(['deposit_enabled' => true, 'withdraw_enabled' => false,
                    'withdraw_release_hours' => 24, 'deposit_expiry_minutes' => $minutes], $admin);
                $this->fail('Invalid expiry duration must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('deposit_expiry_minutes', $exception->errors());
            }
        }
        $this->assertSame(60, $settings->depositExpiryMinutes());
        $this->assertSame(0, PaymentGatewayEvent::query()->where('event_type', 'ydpay.settings.updated')->count());
    }

    public function test_ydpay_expiry_scheduler_does_not_touch_manual_or_qc168_deposits(): void
    {
        $order = $this->deposit();
        $order->forceFill(['gateway_provider' => 'qc168', 'gateway_payment_status' => 'pending', 'created_at' => now()->subDays(2)])->save();
        $manual = $order->replicate();
        $manual->forceFill(['gateway_provider' => null, 'deposit_method' => 'manual', 'merchant_order_id' => null])->save();
        $this->artisan('ydpay:process-orders deposit')->assertSuccessful();
        $this->assertSame('pending', $order->fresh()->gateway_payment_status);
        $this->assertSame('pending', $manual->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_sandbox_create_is_quarantined_and_cannot_later_credit(): void
    {
        Http::fake(['gateway.example/api/pay/create_order' => Http::response($this->signed([
            'retCode' => '0', 'payOrderId' => '123456789012345', 'payJumpUrl' => 'https://cashier.example/pay', 'sandbox' => 1,
        ]))]);
        try {
            app(YdPayRechargeService::class)->create($this->user(), '50000');
            $this->fail('Sandbox order must not reach a real cashier redirect.');
        } catch (\RuntimeException) {
            $order = RechargeRequest::query()->sole();
            $this->assertSame('sandbox_review', $order->gateway_payment_status);
            $this->assertNull($order->gateway_payment_url);
        }
        try {
            app(YdPayRechargeService::class)->process($this->depositPayload($order, '2'), 'sync');
            $this->fail('Quarantined sandbox order must never credit.');
        } catch (\RuntimeException) {
            $this->assertSame(0, WalletTransaction::query()->count());
        }
    }

    #[DataProvider('payoutStates')]
    public function test_every_payout_query_status_uses_ydpay_semantics_and_keeps_unpaid_funds_locked(string $status, string $state): void
    {
        [$request, $attempt] = $this->payout();
        $payload = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, $status), 'retCode' => '0']);
        app(YdPayWithdrawalService::class)->process($payload, 'sync');
        $this->assertSame($state, $request->fresh()->payout_status);
        $this->assertSame($status === '2' ? '120000.00' : '420000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame($status === '3', $request->fresh()->canCancelPayout());
        $this->assertNotNull($request->fresh()->gateway_last_synced_at);
    }

    public static function payoutStates(): array
    {
        return [['0', 'processing'], ['1', 'processing'], ['2', 'completed'], ['3', 'failed'],
            ['4', 'processing'], ['5', 'processing'], ['6', 'refund_review']];
    }

    public function test_failed_payout_cannot_regress_and_old_attempt_sync_is_never_sent_to_qc168(): void
    {
        [$request, $attempt] = $this->payout();
        foreach (['3', '1', '4', '5'] as $status) {
            app(YdPayWithdrawalService::class)->process($this->signed([...$this->payoutPayload($attempt->merchant_order_id, $status), 'retCode' => '0']), 'sync');
        }
        $this->assertSame('failed', $attempt->fresh()->gateway_status);
        $this->assertSame('failed', $request->fresh()->payout_status);
        try {
            app(Qc168WithdrawalPayoutService::class)->syncAttempt($attempt, 'sync');
            $this->fail('A YDPAY attempt cannot be sent to QC168.');
        } catch (\RuntimeException) {
            Http::assertNothingSent();
        }
    }

    public function test_instant_approval_dispatches_ydpay_with_zero_delay_and_one_attempt(): void
    {
        [$request] = $this->payout(false);
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        Gate::before(fn () => true);
        Http::fake(function ($http) {
            if (str_ends_with($http->url(), '/api/agentpay/apply')) {
                return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012346', 'gatewayId' => '22']));
            }

            return Http::response($this->signed([...$this->payoutPayload($http['mchOrderNo'], '5'), 'retCode' => '0']));
        });
        $approved = app(YdPayWithdrawalService::class)->approve($request, $admin, 'Instant YDPAY approval', true);
        $this->assertSame('gateway_instant', $approved->approval_mode);
        $this->assertSame(0, $approved->gateway_release_delay_hours_snapshot);
        $this->assertTrue($approved->reviewed_at->equalTo($approved->gateway_release_at));
        $this->assertSame('processing', $approved->payout_status);
        $this->assertSame('5', $approved->gateway_meta['ydpay_status']);
        $this->assertSame(1, $approved->payoutAttempts()->count());
        $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('payment_gateway_events', ['provider' => 'ydpay', 'event_type' => 'withdrawal.approved_gateway_instant']);
    }

    public function test_retry_and_cancel_require_fresh_failure_even_when_local_failure_is_preserved(): void
    {
        [$request, $attempt] = $this->payout();
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        $service->process($this->payoutPayload($attempt->merchant_order_id, '3'), 'callback');
        Http::fake(['gateway.example/api/agentpay/query_order' => Http::response($this->signed([
            ...$this->payoutPayload($attempt->merchant_order_id, '1'), 'retCode' => '0',
        ]))]);
        foreach (['retry', 'cancel'] as $operation) {
            try {
                $service->{$operation}($request->fresh(), $admin, 'Verify fresh state');
                $this->fail('A fresh processing result cannot authorize a new payout or refund.');
            } catch (\RuntimeException) {
                $this->assertSame('failed', $request->fresh()->payout_status);
                $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
                $this->assertSame(1, $request->payoutAttempts()->count());
                $this->assertSame(0, WalletTransaction::query()->count());
            }
        }
        Http::assertSentCount(2);
    }

    public function test_uncertain_retry_never_displays_the_previous_attempt_as_current_failure(): void
    {
        [$request, $attempt] = $this->payout();
        $admin = $this->loginAdmin();
        $failure = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '3'), 'retCode' => '0']);
        Http::fake(function ($http) use ($failure) {
            if (str_ends_with($http->url(), '/api/agentpay/query_order')) {
                return Http::response($failure);
            }
            throw new ConnectionException('Create timeout');
        });
        try {
            app(YdPayWithdrawalService::class)->retry($request, $admin, 'Retry confirmed failure');
            $this->fail('Ambiguous submission must be reported.');
        } catch (\RuntimeException) {
            $this->assertSame('create_pending', $request->fresh()->gateway_payment_status);
            $this->assertArrayNotHasKey('ydpay_status', $request->fresh()->gateway_meta);
            $this->assertSame('failed', $attempt->fresh()->gateway_status);
            $this->assertSame(2, $request->payoutAttempts()->count());
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
        }
    }

    private function depositPayload(RechargeRequest $order, string $status): array
    {
        return $this->signed(['retCode' => '0', 'mchId' => '502002001', 'gatewayId' => $order->gateway_channel,
            'mchOrderNo' => $order->merchant_order_id, 'payOrderId' => '123456789012345',
            'amount' => '5000000', 'currency' => 'VND', 'status' => $status]);
    }

    public function test_admin_recharge_list_and_detail_identify_provider_and_sync_ydpay(): void
    {
        $order = $this->deposit();
        $other = $order->replicate();
        $other->forceFill(['gateway_provider' => 'qc168', 'merchant_order_id' => 'QC-OTHER'])->save();
        $this->loginAdmin();
        app()->setLocale('en');
        Http::fake(['gateway.example/api/pay/query_order' => Http::response($this->depositPayload($order, '1'))]);
        Livewire::test(ListRechargeRequests::class)
            ->assertCanSeeTableRecords([$order, $other])
            ->assertActionHidden(TestAction::make('syncGateway')->table($other))
            ->assertActionHidden(TestAction::make('syncGatewayAttention')->table($other))
            ->filterTable('gateway_provider', 'ydpay')->assertCanSeeTableRecords([$order])->assertCanNotSeeTableRecords([$other]);
        Livewire::test(ViewRechargeRequest::class, ['record' => $other->getRouteKey()])
            ->assertActionHidden('syncGateway');
        Livewire::test(ViewRechargeRequest::class, ['record' => $order->getRouteKey()])
            ->assertSee('YDPAY')->assertActionVisible('syncGateway')->callAction('syncGateway')->assertHasNoActionErrors()
            ->assertRedirect();
        Livewire::test(ViewRechargeRequest::class, ['record' => $order->getRouteKey()])
            ->assertSee('Awaiting payment');
        Http::assertSentCount(1);
        $this->assertSame('pending', $order->fresh()->gateway_payment_status);
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_admin_withdrawal_list_and_detail_offer_ydpay_modes_and_hide_retired_qc168_actions(): void
    {
        [$request] = $this->payout(false);
        $this->loginAdmin();
        app()->setLocale('en');
        config(['services.qc168.enabled' => true]);
        $this->mock(Qc168Gateway::class)->shouldReceive('isWithdrawalAvailable')->andReturn(true);
        $view = Livewire::test(ViewWithdrawRequest::class, ['record' => $request->getRouteKey()])
            ->assertActionEnabled('approve_ydpay')->assertActionEnabled('approve_ydpay_instant')
            ->assertSee('YDPAY · Approve')->assertDontSee('QC168 · Approve')
            ->assertActionHidden('approve_gateway_scheduled')->assertActionHidden('approve_gateway_instant');
        Livewire::test(ListWithdrawRequests::class)
            ->assertActionEnabled(TestAction::make('approve_ydpay')->table($request))
            ->assertActionEnabled(TestAction::make('approve_ydpay_instant')->table($request))
            ->assertActionHidden(TestAction::make('approve_gateway_scheduled')->table($request))
            ->assertActionHidden(TestAction::make('approve_gateway_instant')->table($request));
        Setting::setValue('ydpay_withdraw_enabled', false);
        $view->assertActionDisabled('approve_ydpay')->assertActionDisabled('approve_ydpay_instant')->assertActionEnabled('reject');
        Http::assertNothingSent();
    }

    public function test_payout_sandbox_or_mismatched_query_evidence_never_finalizes(): void
    {
        [$request, $attempt] = $this->payout();
        foreach ([['sandbox' => '1'], ['amount' => '30000000'], ['gatewayId' => '19'], ['status' => 'completed'], ['retCode' => '9999']] as $changes) {
            try {
                app(YdPayWithdrawalService::class)->process($this->signed([
                    ...$this->payoutPayload($attempt->merchant_order_id, '2'), 'retCode' => '0', ...$changes,
                ]), 'sync');
                $this->fail('Mismatched payout evidence must not finalize.');
            } catch (\RuntimeException) {
                $this->assertSame('submitted', $request->fresh()->payout_status);
                $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
            }
        }
    }

    public function test_sandbox_payout_creation_stops_before_query_or_finalization(): void
    {
        [$request] = $this->payout(false);
        $admin = $this->loginAdmin();
        Http::fake(['gateway.example/api/agentpay/apply' => Http::response($this->signed([
            'retCode' => '0', 'agentpayOrderId' => '123456789012346', 'gatewayId' => '22', 'sandbox' => '1',
        ]))]);
        try {
            app(YdPayWithdrawalService::class)->approve($request, $admin, instant: true);
            $this->fail('A sandbox payout cannot finalize a real withdrawal.');
        } catch (\RuntimeException) {
            $this->assertSame('refund_review', $request->fresh()->payout_status);
            $this->assertSame('sandbox_response', $request->fresh()->gateway_meta['environment_review']);
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
            $this->assertSame(0, WalletTransaction::query()->count());
            Http::assertSentCount(1);
        }
    }

    public function test_instant_approval_permission_is_enforced_and_transport_failure_keeps_reserve(): void
    {
        [$request] = $this->payout(false);
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        $admin->givePermissionTo(Permission::findOrCreate('ApproveScheduledGateway:Withdrawal', 'admin'));
        try {
            app(YdPayWithdrawalService::class)->approve($request, $admin, instant: true);
            $this->fail('Scheduled permission cannot authorize instant payout.');
        } catch (AuthorizationException) {
            $this->assertSame('pending', $request->fresh()->status);
        }
        $admin->givePermissionTo(Permission::findOrCreate('ApproveInstantGateway:Withdrawal', 'admin'));
        Http::fake(fn () => throw new ConnectionException('Timeout'));
        try {
            app(YdPayWithdrawalService::class)->approve($request, $admin, instant: true);
            $this->fail('Transport failure should be reported.');
        } catch (\RuntimeException) {
            $this->assertSame('submitted', $request->fresh()->payout_status);
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
            $this->assertSame(1, $request->payoutAttempts()->count());
            $this->assertNull(app(YdPayWithdrawalService::class)->dispatch($request->fresh()));
        }
    }

    public function test_payout_submission_and_query_errors_are_audited_and_visible_without_releasing_funds(): void
    {
        [$request] = $this->payout(false);
        $this->loginAdmin();
        app()->setLocale('en');
        config(['third_party.outbound_proxy' => 'http://sensitive-user:sensitive-password@proxy.example:3128']);
        Http::fake(function ($http) {
            if (str_ends_with($http->url(), '/apply')) {
                return Http::response(['retCode' => 'AMOUNT_INVALID',
                    'retMsg' => 'Amount rejected <script>bad()</script> DOC_DEMO_KEY_ONLY sensitive-user sensitive-password '.$http['sign'],
                    'secret' => 'NEVER_STORE_BODY', 'sign' => str_repeat('a', 32)]);
            }

            return Http::response(['retCode' => '9999', 'retMsg' => 'Payout order not found']);
        });
        Livewire::test(ListWithdrawRequests::class)
            ->callAction(TestAction::make('approve_ydpay_instant')->table($request), ['admin_remark' => 'Diagnostic test'])
            ->assertNotified();
        $attempt = $request->payoutAttempts()->sole();
        $this->assertStringContainsString('AMOUNT_INVALID', $attempt->failure_reason);
        try {
            app(YdPayWithdrawalService::class)->sync($request->fresh());
            $this->fail('An unsigned provider error cannot be payment evidence.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('9999', $exception->getMessage());
        }
        $request->refresh();
        $this->assertSame('AMOUNT_INVALID', $request->gateway_meta['ydpay_submission_error']['retCode']);
        $this->assertSame('9999', $request->gateway_meta['ydpay_last_error']['retCode']);
        $this->assertSame('submitted', $request->payout_status);
        $this->assertSame('create_pending', $request->gateway_payment_status);
        $this->assertSame(1, $request->payoutAttempts()->count());
        $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $events = PaymentGatewayEvent::query()->where('event_type', 'ydpay.request.error')->get();
        $this->assertCount(2, $events);
        $this->assertFalse($events->first()->signature_valid);
        $this->assertSame($attempt->id, $events->first()->withdrawal_payout_attempt_id);
        $stored = $events->toJson().$request->toJson().$attempt->fresh()->toJson();
        foreach (['DOC_DEMO_KEY_ONLY', 'sensitive-user', 'sensitive-password', 'NEVER_STORE_BODY', str_repeat('a', 32), '<script>'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        Livewire::test(ListWithdrawRequests::class)->assertSee('Payout order not found');
        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->getRouteKey()])
            ->assertSee('AMOUNT_INVALID')->assertSee('Payout order not found');
        Http::assertSentCount(2);
    }

    public function test_deposit_errors_preserve_original_reason_and_show_in_admin(): void
    {
        Http::fake(['gateway.example/*' => Http::response(['retCode' => 'LIMIT', 'retMsg' => 'Deposit limit exceeded'])]);
        try {
            app(YdPayRechargeService::class)->create($this->user(), '50000');
            $this->fail('Provider rejection must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Deposit limit exceeded', $exception->getMessage());
        }
        $order = RechargeRequest::query()->sole();
        $this->assertSame('LIMIT', $order->gateway_meta['ydpay_submission_error']['retCode']);
        $this->assertSame('pending', $order->status);
        $event = PaymentGatewayEvent::query()->where('event_type', 'ydpay.request.error')->sole();
        $this->assertSame($order->id, $event->recharge_request_id);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->loginAdmin();
        Livewire::test(ListRechargeRequests::class)->assertSee('Deposit limit exceeded');
        Livewire::test(ViewRechargeRequest::class, ['record' => $order->getRouteKey()])->assertSee('Deposit limit exceeded');
        app(YdPayRechargeService::class)->process($this->depositPayload($order, '2'), 'sync');
        $this->assertTrue($order->fresh()->isPaymentConfirmed());
        $this->assertNull($order->fresh()->gateway_fail_reason);
        $this->assertSame('LIMIT', $order->fresh()->gateway_meta['ydpay_submission_error']['retCode']);
    }

    #[DataProvider('diagnosticResponses')]
    public function test_non_payment_http_errors_are_diagnostic_only(mixed $body, int $httpStatus, string $kind): void
    {
        [$request, $attempt] = $this->payout();
        Http::fake(['gateway.example/*' => Http::response($body, $httpStatus)]);
        try {
            app(YdPayWithdrawalService::class)->sync($request);
            $this->fail('Invalid evidence must not update financial status.');
        } catch (\RuntimeException) {
            $event = PaymentGatewayEvent::query()->where('event_type', 'ydpay.request.error')->sole();
            $this->assertSame($kind, $event->payload['kind']);
            $this->assertSame($httpStatus, $event->payload['http_status']);
            $this->assertSame('create_pending', $attempt->fresh()->gateway_status);
            $this->assertSame('submitted', $request->fresh()->payout_status);
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
        }
    }

    public static function diagnosticResponses(): array
    {
        return [
            ['<html>DO_NOT_STORE_BODY</html>', 502, 'invalid_json'],
            [['retCode' => '0', 'sign' => 'invalid'], 200, 'invalid_signature'],
            [['retCode' => 'DENIED', 'retMsg' => 'Access denied'], 403, 'http_error'],
            [['retCode' => ['malformed'], 'retMsg' => ['malformed']], 200, 'provider_error'],
        ];
    }

    public function test_query_error_after_completed_callback_cannot_regress_or_overwrite_the_financial_result(): void
    {
        [$request, $attempt] = $this->payout();
        Http::fake(function () use ($attempt) {
            app(YdPayWithdrawalService::class)->process($this->payoutPayload($attempt->merchant_order_id, '2'), 'callback');

            return Http::response(['retCode' => '9999', 'retMsg' => 'Order not found']);
        });
        try {
            app(YdPayWithdrawalService::class)->sync($request);
            $this->fail('Query error must be reported separately.');
        } catch (\RuntimeException) {
            $this->assertSame('completed', $request->fresh()->payout_status);
            $this->assertSame('completed', $attempt->fresh()->gateway_status);
            $this->assertNull($request->fresh()->gateway_fail_reason);
            $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);
            $this->assertSame(0, WalletTransaction::query()->count());
            $this->assertSame(1, PaymentGatewayEvent::query()->where('event_type', 'ydpay.request.error')->count());
        }
    }

    private function loginAdmin(): AdminUser
    {
        $admin = AdminUser::query()->create(['username' => 'yd-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        Gate::before(fn () => true);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    #[DataProvider('payoutAccountWhitespace')]
    public function test_new_attempts_trim_account_boundaries_without_rewriting_history_or_double_paying(string $mode, string $raw, string $clean): void
    {
        $retry = in_array($mode, ['retry', 'not_accepted'], true);
        [$request, $old] = $this->payout($retry);
        $request->update(['bank_account_no' => $raw]);
        $old?->update(['bank_account_no_snapshot' => $raw]);
        $oldOrder = $old?->merchant_order_id;
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        Http::fake(function ($http) use ($mode, $oldOrder, $clean) {
            if (str_ends_with($http->url(), '/apply')) {
                $this->assertSame($clean, $http['accountNo']);
                $this->assertTrue(app(YdPayGateway::class)->verify($http->data()));

                return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012346', 'gatewayId' => '22']));
            }
            if ($mode === 'not_accepted' && $http['mchOrderNo'] === $oldOrder) {
                return Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在']);
            }

            return Http::response($this->signed([...$this->payoutPayload($http['mchOrderNo'], $http['mchOrderNo'] === $oldOrder ? '3' : '1'), 'retCode' => '0']));
        });
        if ($mode === 'not_accepted') {
            $service->retryNotAccepted($request, $admin, $oldOrder, 'Support confirmed never accepted or paid; cannot execute later', 'Trim account boundary whitespace', true);
        } elseif ($mode === 'retry') {
            $service->retry($request, $admin, 'Trim account boundary whitespace');
        } else {
            $service->approve($request, $admin, instant: $mode === 'instant');
            if ($mode === 'scheduled') {
                $this->travel(25)->hours();
                try {
                    $service->dispatch($request->fresh());
                } finally {
                    $this->travelBack();
                }
            }
        }
        $new = $request->payoutAttempts()->latest('attempt_no')->firstOrFail();
        $this->assertSame($clean, $new->bank_account_no_snapshot);
        $this->assertSame($raw !== $clean, $new->provider_meta['bank_account_no_trimmed']);
        $this->assertSame($raw, $request->fresh()->bank_account_no);
        if ($old) {
            $this->assertSame($raw, $old->fresh()->bank_account_no_snapshot);
            $this->assertSame($oldOrder, $old->fresh()->merchant_order_id);
            $this->assertNotSame($oldOrder, $new->merchant_order_id);
        }
        $event = PaymentGatewayEvent::where('withdrawal_payout_attempt_id', $new->id)
            ->where('event_type', $retry ? 'withdrawal.gateway_retry' : 'withdrawal.gateway_submitted')->sole();
        $this->assertSame($raw !== $clean, $event->payload['bank_account_no_trimmed']);
        $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertNull($service->dispatch($request->fresh()));
        $paid = $this->payoutPayload($new->merchant_order_id, '2');
        $service->process($paid, 'callback');
        $service->process($paid, 'callback');
        $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(1, PaymentGatewayEvent::where('event_type', 'withdrawal.gateway_completed')->count());
        $this->assertSame($retry ? 2 : 1, $request->payoutAttempts()->count());
        $this->assertCount(1, Http::recorded(fn ($http) => str_ends_with($http->url(), '/apply')));
    }

    public static function payoutAccountWhitespace(): array
    {
        return [
            'plain' => ['instant', '00012345678', '00012345678'],
            'ASCII' => ['instant', " \t\r\n00012345678\r\n\t ", '00012345678'],
            'Unicode separators' => ['instant', "\u{00A0}\u{2009}\u{3000}00012345678\u{3000}\u{00A0}", '00012345678'],
            'BOM' => ['instant', "\u{FEFF} 00012345678 \u{FEFF}", '00012345678'],
            'internal characters retained' => ['instant', ' 000 12345678 ', '000 12345678'],
            'scheduled' => ['scheduled', "\u{00A0}00012345678\r\n", '00012345678'],
            'verified failure retry' => ['retry', "\u{00A0}00012345678\r\n", '00012345678'],
            'confirmed non-acceptance retry' => ['not_accepted', "\u{00A0}00012345678\r\n", '00012345678'],
        ];
    }

    #[DataProvider('invalidPayoutAccounts')]
    public function test_invalid_cleaned_account_is_blocked_before_approval_or_submission(string $raw): void
    {
        [$request] = $this->payout(false);
        $request->update(['bank_account_no' => $raw]);
        try {
            app(YdPayWithdrawalService::class)->approve($request, $this->loginAdmin(), instant: true);
            $this->fail('Invalid cleaned accounts must not be approved or submitted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('bank_account_no', $exception->errors());
            $this->assertSame('pending', $request->fresh()->status);
            $this->assertSame(0, $request->payoutAttempts()->count());
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
            $this->assertSame(0, WalletTransaction::query()->count());
        }
        Http::assertNothingSent();
    }

    public static function invalidPayoutAccounts(): array
    {
        return [[" \t\r\n"], ["\u{00A0}\u{3000}\u{FEFF}"], [' '.str_repeat('1', 65).' ']];
    }

    #[DataProvider('roundedPayouts')]
    public function test_new_payouts_round_half_up_and_finalize_original_reserve(string $net, string $rounded, string $adjustment, string $mode): void
    {
        [$request, $old] = $this->payout($mode === 'retry');
        $request->update(['net_amount' => $net]);
        $admin = $this->loginAdmin();
        Http::fake(function ($http) use ($old, $rounded) {
            if (str_ends_with($http->url(), '/apply')) {
                $this->assertSame(app(YdPayGateway::class)->minorAmount($rounded), $http['amount']);

                return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012346', 'gatewayId' => '22']));
            }

            return Http::response($this->signed([...$this->payoutPayload($http['mchOrderNo'], $http['mchOrderNo'] === $old?->merchant_order_id ? '3' : '2'),
                'retCode' => '0', 'amount' => app(YdPayGateway::class)->minorAmount($http['mchOrderNo'] === $old?->merchant_order_id ? $old->amount : $rounded)]));
        });
        $service = app(YdPayWithdrawalService::class);
        if ($mode === 'retry') {
            $service->retry($request, $admin, 'Verified failure');
        } else {
            $service->approve($request, $admin, instant: $mode === 'instant');
            if ($mode === 'scheduled') {
                $this->travel(25)->hours();
                try {
                    $service->dispatch($request->fresh());
                } finally {
                    $this->travelBack();
                }
            }
        }
        $attempt = $request->payoutAttempts()->latest('attempt_no')->firstOrFail();
        $this->assertSame($rounded, $attempt->amount);
        $this->assertSame($net, $attempt->provider_meta['original_net_amount']);
        $this->assertSame($adjustment, $attempt->provider_meta['rounding_adjustment']);
        $this->assertSame('half_up_vnd', $attempt->provider_meta['rounding_policy']);
        $this->assertSame($net, $request->fresh()->net_amount);
        $service->process($this->signed([...$this->payoutPayload($attempt->merchant_order_id, '2'), 'amount' => app(YdPayGateway::class)->minorAmount($rounded)]), 'callback');
        $this->assertSame('completed', $request->fresh()->payout_status);
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(1, PaymentGatewayEvent::where('event_type', 'withdrawal.gateway_completed')->count());
    }

    public static function roundedPayouts(): array
    {
        return [
            ['279000.00', '279000.00', '0.00', 'instant'],
            ['279000.01', '279000.00', '-0.01', 'instant'],
            ['279000.49', '279000.00', '-0.49', 'instant'],
            ['279000.50', '279001.00', '0.50', 'instant'],
            ['279000.51', '279001.00', '0.49', 'instant'],
            ['279000.99', '279001.00', '0.01', 'instant'],
            ['279000.49', '279000.00', '-0.49', 'scheduled'],
            ['279000.50', '279001.00', '0.50', 'scheduled'],
            ['279000.51', '279001.00', '0.49', 'scheduled'],
            ['279000.49', '279000.00', '-0.49', 'retry'],
            ['279000.50', '279001.00', '0.50', 'retry'],
            ['279000.51', '279001.00', '0.49', 'retry'],
        ];
    }

    public function test_previously_rounded_up_attempt_keeps_its_amount_and_metadata_on_completion(): void
    {
        [$request, $attempt] = $this->payout();
        $request->update(['net_amount' => '278999.01']);
        $meta = ['original_net_amount' => '278999.01', 'rounding_subsidy' => '0.99', 'rounding_policy' => 'ceil_vnd_merchant_cost'];
        $attempt->update(['provider_meta' => $meta]);
        app(YdPayWithdrawalService::class)->process($this->payoutPayload($attempt->merchant_order_id, '2'), 'callback');
        $this->assertSame('279000.00', $attempt->fresh()->amount);
        $this->assertSame($meta, $attempt->fresh()->provider_meta);
        $this->assertSame('278999.01', $request->fresh()->net_amount);
        $this->assertSame('completed', $request->fresh()->payout_status);
        $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        Http::assertNothingSent();
    }

    public function test_rounding_to_zero_does_not_create_or_submit_a_payout_attempt(): void
    {
        [$request] = $this->payout(false);
        $request->update(['net_amount' => '0.49']);
        try {
            app(YdPayWithdrawalService::class)->approve($request, $this->loginAdmin(), instant: true);
            $this->fail('A zero payout must be blocked before submission.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('YDPAY rounded payout amount must be at least 1 VND.', $exception->getMessage());
            $this->assertSame(0, $request->payoutAttempts()->count());
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
            $this->assertSame('18455.00', Wallet::query()->sole()->balance);
            $this->assertSame(0, WalletTransaction::query()->count());
        }
        Http::assertNothingSent();
    }

    public function test_confirmed_not_accepted_retry_preserves_old_attempt_and_repeated_click_cannot_resubmit(): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $admin = $this->loginAdmin();
        $this->fakeNotAcceptedRetry($old->merchant_order_id);
        $before = $old->fresh()->getAttributes();
        $service = app(YdPayWithdrawalService::class);
        $new = $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123: never accepted, debited, paid; cannot execute later', 'Integer VND correction', true);
        $this->assertNotSame($old->merchant_order_id, $new->merchant_order_id);
        $this->assertSame(2, $new->attempt_no);
        $this->assertSame('279001.00', $new->amount);
        $this->assertSame('0.49', $new->provider_meta['rounding_adjustment']);
        foreach (['merchant_order_id', 'amount', 'gateway_status', 'failure_reason', 'provider_response'] as $field) {
            $this->assertSame($before[$field] ?? null, $old->fresh()->getAttributes()[$field] ?? null, $field);
        }
        $this->assertSame($admin->id, data_get($old->fresh()->provider_meta, 'not_accepted_confirmation.admin_user_id'));
        $event = PaymentGatewayEvent::where('event_type', 'ydpay.payout.not_accepted_confirmed')->sole();
        $this->assertSame($old->id, $event->withdrawal_payout_attempt_id);
        $this->assertSame('代付订单不存在', data_get($event->payload, 'query_diagnostic.retMsg'));
        try {
            $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Double click', true);
            $this->fail('A stale form must not create another attempt.');
        } catch (\RuntimeException) {
            $this->assertSame(2, $request->payoutAttempts()->count());
        }
        $paid = $this->signed([...$this->payoutPayload($new->merchant_order_id, '2'), 'amount' => '27900100']);
        $service->process($paid, 'callback');
        $service->process($paid, 'callback');
        $this->assertSame('completed', $request->fresh()->payout_status);
        $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(1, PaymentGatewayEvent::where('event_type', 'withdrawal.gateway_completed')->count());
        Http::assertSentCount(3);
    }

    #[DataProvider('notAcceptedBlockingQueries')]
    public function test_not_accepted_retry_blocks_every_query_except_exact_not_found(string $result): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $admin = $this->loginAdmin();
        Http::fake(function ($http) use ($result, $old) {
            $this->assertStringEndsWith('/query_order', $http->url());
            if ($result === 'timeout') {
                throw new ConnectionException('Timeout');
            }
            if (in_array($result, ['0', '1', '2', '3', '4', '5', '6'], true)) {
                return Http::response($this->signed([...$this->payoutPayload($old->merchant_order_id, $result), 'retCode' => '0', 'amount' => '27900051']));
            }

            return match ($result) {
                'http500' => Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在'], 500),
                'other_code' => Http::response(['retCode' => '0112', 'retMsg' => '代付订单不存在']),
                'other_reason' => Http::response(['retCode' => '9999', 'retMsg' => '平台暂未完成本次请求']),
                'invalid_json' => Http::response('not json'),
                default => Http::response(['retCode' => '0', 'status' => '3']),
            };
        });
        try {
            app(YdPayWithdrawalService::class)->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Retry', true);
            $this->fail('Unsafe query evidence must block a new payout.');
        } catch (\RuntimeException) {
            $this->assertSame(1, $request->payoutAttempts()->count());
            $this->assertNull(data_get($old->fresh()->provider_meta, 'not_accepted_confirmation'));
            $this->assertSame('18455.00', Wallet::query()->sole()->balance);
            $this->assertSame($result === '2' ? '120000.00' : '420000.00', Wallet::query()->sole()->locked_balance);
        }
        Http::assertSentCount($result === 'timeout' ? 0 : 1);
    }

    public static function notAcceptedBlockingQueries(): array
    {
        return array_map(fn ($value) => [$value], ['0', '1', '2', '3', '4', '5', '6', 'timeout', 'http500', 'other_code', 'other_reason', 'invalid_json', 'unsigned_success']);
    }

    public function test_overlapping_not_accepted_retries_recheck_current_attempt_after_query(): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        $overlap = false;
        Http::fake(function ($http) use ($request, $old, $admin, $service, &$overlap) {
            if (str_ends_with($http->url(), '/apply')) {
                return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012346', 'gatewayId' => '22']));
            }
            if ($http['mchOrderNo'] !== $old->merchant_order_id) {
                return Http::response($this->signed([...$this->payoutPayload($http['mchOrderNo'], '1'), 'retCode' => '0', 'amount' => '27900100']));
            }
            if (! $overlap) {
                $overlap = true;
                $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Overlapping operator', true);
            }

            return Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在']);
        });
        try {
            $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'First operator', true);
            $this->fail('Stale eligibility must be rejected under the lock.');
        } catch (\RuntimeException) {
            $this->assertSame(2, $request->payoutAttempts()->count());
            $this->assertSame(1, PaymentGatewayEvent::where('event_type', 'ydpay.payout.not_accepted_confirmed')->count());
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
            $this->assertSame(0, WalletTransaction::query()->count());
        }
        $this->assertCount(1, Http::recorded(fn ($http) => str_ends_with($http->url(), '/apply')));
    }

    #[DataProvider('lateOldPayoutStates')]
    public function test_old_attempt_activity_after_retry_cannot_double_finalize(string $oldStatus, bool $newAlreadyPaid): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        $this->fakeNotAcceptedRetry($old->merchant_order_id);
        $new = $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Retry', true);
        $paid = $this->signed([...$this->payoutPayload($new->merchant_order_id, '2'), 'amount' => '27900100']);
        if ($newAlreadyPaid) {
            $service->process($paid, 'callback');
        }
        $service->process($this->signed([...$this->payoutPayload($old->merchant_order_id, $oldStatus), 'retCode' => '0', 'amount' => '27900051']), 'sync');
        $service->process($paid, 'callback');
        $service->process($paid, 'callback');
        $this->assertSame('refund_review', $request->fresh()->payout_status);
        $this->assertSame($newAlreadyPaid ? '120000.00' : '420000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame($newAlreadyPaid ? 1 : 0, PaymentGatewayEvent::where('event_type', 'withdrawal.gateway_completed')->count());
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        Http::assertSentCount(3);
    }

    public static function lateOldPayoutStates(): array
    {
        return [['2', false], ['2', true], ['1', false]];
    }

    public function test_not_accepted_retry_requires_confirmation_and_both_permissions(): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $admin = AdminUser::query()->create(['username' => 'recovery-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        $denied = 'retryGateway';
        Gate::before(function ($user, $ability) use (&$denied) {
            return $ability !== $denied;
        });
        $service = app(YdPayWithdrawalService::class);
        foreach (['retryGateway', 'confirmGatewayUnpaid'] as $denied) {
            try {
                $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Retry', true);
                $this->fail('Both permissions are mandatory.');
            } catch (AuthorizationException) {
                $this->assertSame(1, $request->payoutAttempts()->count());
            }
        }
        $denied = '';
        foreach ([['', 'Retry', true], ['Ticket 123', '', true], ['Ticket 123', 'Retry', false]] as [$evidence, $reason, $confirmed]) {
            try {
                $service->retryNotAccepted($request, $admin, $old->merchant_order_id, $evidence, $reason, $confirmed);
                $this->fail('Explicit evidence and acknowledgement are mandatory.');
            } catch (ValidationException) {
                $this->assertSame(1, $request->payoutAttempts()->count());
            }
        }
        Http::assertNothingSent();
    }

    public function test_not_accepted_action_is_available_on_list_and_detail_but_hidden_after_acceptance(): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $this->loginAdmin();
        Livewire::test(ListWithdrawRequests::class)->assertActionVisible(TestAction::make('retry_ydpay_not_accepted')->table($request))
            ->assertActionVisible(TestAction::make('cancel_ydpay_not_accepted')->table($request));
        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->getRouteKey()])->assertActionVisible('retry_ydpay_not_accepted')
            ->assertActionVisible('cancel_ydpay_not_accepted');
        $old->update(['gateway_order_uid' => 'accepted-order']);
        Livewire::test(ListWithdrawRequests::class)->assertActionHidden(TestAction::make('retry_ydpay_not_accepted')->table($request))
            ->assertActionHidden(TestAction::make('cancel_ydpay_not_accepted')->table($request));
        Livewire::test(ViewWithdrawRequest::class, ['record' => $request->getRouteKey()])->assertActionHidden('retry_ydpay_not_accepted')
            ->assertActionHidden('cancel_ydpay_not_accepted');
        Http::assertNothingSent();
    }

    public function test_cancel_not_accepted_with_blank_notes_releases_only_this_reserve_once_and_never_resubmits(): void
    {
        [$request, $attempt] = $this->uncertainFractionalPayout();
        $this->recordReserve($request);
        $admin = $this->loginAdmin();
        Http::fake(['*/api/agentpay/query_order' => Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在'])]);
        Livewire::test(ListWithdrawRequests::class)
            ->callAction(TestAction::make('cancel_ydpay_not_accepted')->table($request), [
                'merchant_order_id' => $attempt->merchant_order_id, 'confirmed' => true,
            ])->assertHasNoActionErrors();

        $service = app(YdPayWithdrawalService::class);
        $this->assertSame('cancelled', $request->fresh()->payout_status);
        $this->assertFalse($service->canConfirmNotAccepted($request->fresh()));
        $this->assertFalse($request->fresh()->canRetryPayout());
        $this->assertSame(1, $request->payoutAttempts()->count());
        $this->assertSame($admin->id, data_get($attempt->fresh()->provider_meta, 'not_accepted_confirmation.admin_user_id'));
        $this->assertSame(1, PaymentGatewayEvent::where('event_type', 'withdrawal.gateway_cancelled')->count());
        try {
            $service->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, null, null, true);
            $this->fail('A repeated click must not release the reserve twice.');
        } catch (\RuntimeException) {
            $this->assertSame('300000.00', WalletTransaction::where('type', 'withdraw_gateway_cancelled')->sole()->amount);
        }
        $this->artisan('ydpay:process-orders withdraw')->assertSuccessful();
        Http::assertSentCount(1);
        $late = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '2'), 'amount' => '27900051']);
        $this->assertSame('financial_review', $service->process($late, 'callback'));
        $this->assertSame('refund_review', $request->fresh()->payout_status);
        $this->assertSame('318455.00', Wallet::sole()->balance);
        $this->assertSame('120000.00', Wallet::sole()->locked_balance);
    }

    public function test_cancel_not_accepted_requires_permission_acknowledgement_and_current_order(): void
    {
        [$request, $attempt] = $this->uncertainFractionalPayout();
        $admin = AdminUser::create(['username' => 'cancel-admin', 'password' => bcrypt('password'), 'status' => 'active']);
        $allowed = false;
        Gate::before(function ($user, $ability) use (&$allowed) {
            return $ability === 'cancelGateway' && $allowed;
        });
        $service = app(YdPayWithdrawalService::class);
        try {
            $service->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, null, null, true);
            $this->fail('Missing cancellation permission.');
        } catch (AuthorizationException) {
            $allowed = true;
        }
        try {
            $service->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, '', '', false);
            $this->fail('Unconfirmed cancellation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('confirmed', $exception->errors());
        }
        try {
            $service->cancelNotAccepted($request, $admin, 'stale', null, null, true);
            $this->fail('Stale order number.');
        } catch (\RuntimeException) {
            $this->assertSame('submitted', $request->fresh()->payout_status);
        }
        Http::assertNothingSent();
    }

    public function test_cancel_not_accepted_rechecks_state_and_reserve_after_lookup(): void
    {
        [$request, $attempt] = $this->uncertainFractionalPayout();
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        $duringQuery = null;
        Http::fake(function () use (&$duringQuery) {
            if ($duringQuery) {
                $duringQuery();
            }

            return Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在']);
        });
        foreach (['missing', 'wrong_amount', 'paid_during_query'] as $case) {
            if ($case === 'wrong_amount') {
                $this->recordReserve($request)->update(['amount' => $request->net_amount]);
            }
            if ($case === 'paid_during_query') {
                WalletTransaction::sole()->update(['amount' => $request->amount]);
                $duringQuery = fn () => $service->process($this->signed([
                    ...$this->payoutPayload($attempt->merchant_order_id, '2'), 'amount' => '27900051',
                ]), 'callback');
            }
            try {
                $service->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, 'Ticket 123', 'Cancel', true);
                $this->fail('Unsafe refund for '.$case);
            } catch (\RuntimeException) {
                $this->assertSame($duringQuery ? 'completed' : 'submitted', $request->fresh()->payout_status);
                $this->assertNull(data_get($attempt->fresh()->provider_meta, 'not_accepted_confirmation'));
                $this->assertSame('18455.00', Wallet::sole()->balance);
                $this->assertSame(0, WalletTransaction::where('type', 'withdraw_gateway_cancelled')->count());
            }
        }
    }

    public function test_cancel_not_accepted_rejects_unreliable_replies_and_existing_orders(): void
    {
        [$request, $attempt] = $this->uncertainFractionalPayout();
        $this->recordReserve($request);
        $admin = $this->loginAdmin();
        $missing = ['retCode' => '9999', 'retMsg' => '代付订单不存在'];
        $processing = $this->signed([...$this->payoutPayload($attempt->merchant_order_id, '1'), 'retCode' => '0', 'amount' => '27900051']);
        Http::fake(['*/api/agentpay/query_order' => Http::sequence()
            ->push($missing, 500)
            ->push(['retCode' => '9999', 'retMsg' => 'unknown'])
            ->push($missing + ['mchOrderNo' => 'other-order'])
            ->push($missing + ['sandbox' => true])
            ->push($missing + ['agentpayOrderId' => 'existing-order'])
            ->push($missing + ['status' => '2'])
            ->push($missing + ['sign' => 'invalid'])
            ->push($processing)]);
        for ($i = 0; $i < 8; $i++) {
            try {
                app(YdPayWithdrawalService::class)->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, null, null, true);
                $this->fail('Unreliable reply or existing order must block cancellation.');
            } catch (\RuntimeException) {
                $this->assertSame('420000.00', Wallet::sole()->locked_balance);
                $this->assertSame(0, WalletTransaction::where('direction', 'credit')->count());
            }
        }
        $this->assertSame('processing', $request->fresh()->payout_status);
        Http::assertSentCount(8);
    }

    public function test_cancel_not_accepted_rolls_back_when_the_wallet_cannot_release_the_reserve(): void
    {
        [$request, $attempt] = $this->uncertainFractionalPayout();
        $this->recordReserve($request);
        Wallet::sole()->update(['locked_balance' => '120000.00']);
        $admin = $this->loginAdmin();
        Http::fake(['*/api/agentpay/query_order' => Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在'])]);
        try {
            app(YdPayWithdrawalService::class)->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, null, null, true);
            $this->fail('Insufficient locked balance.');
        } catch (\RuntimeException) {
            $this->assertSame('submitted', $request->fresh()->payout_status);
            $this->assertSame('create_pending', $attempt->fresh()->gateway_status);
            $this->assertNull(data_get($attempt->fresh()->provider_meta, 'not_accepted_confirmation'));
            $this->assertSame(0, PaymentGatewayEvent::where('event_type', 'ydpay.payout.not_accepted_confirmed')->count());
            $this->assertSame(0, WalletTransaction::where('direction', 'credit')->count());
        }
    }

    public function test_concurrent_not_accepted_cancellations_keep_one_refund_and_the_winning_confirmation(): void
    {
        [$request, $attempt] = $this->uncertainFractionalPayout();
        $this->recordReserve($request);
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        $overlap = false;
        Http::fake(function () use ($request, $attempt, $admin, $service, &$overlap) {
            if (! $overlap) {
                $overlap = true;
                $service->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, 'Ticket 123', 'Confirmed unpaid', true);
            }

            return Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在']);
        });
        try {
            $service->cancelNotAccepted($request, $admin, $attempt->merchant_order_id, null, null, true);
            $this->fail('An overlapping cancellation must be refused.');
        } catch (\RuntimeException) {
            $this->assertSame('cancelled', $request->fresh()->payout_status);
            $this->assertSame('318455.00', Wallet::sole()->balance);
            $this->assertSame('120000.00', Wallet::sole()->locked_balance);
            $event = PaymentGatewayEvent::where('event_type', 'ydpay.payout.not_accepted_confirmed')->sole();
            $this->assertSame('Ticket 123', $event->payload['provider_confirmation']);
            $this->assertSame('Confirmed unpaid', $event->reason);
            $this->assertSame('cancel', $event->payload['resolution']);
            $this->assertSame(1, WalletTransaction::where('type', 'withdraw_gateway_cancelled')->count());
        }
    }

    public function test_uncertain_recovery_submission_is_sent_once_and_never_automatically_retried(): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $admin = $this->loginAdmin();
        $creates = 0;
        Http::fake(function ($http) use (&$creates) {
            if (str_ends_with($http->url(), '/apply')) {
                $creates++;
                throw new ConnectionException('Lost create response');
            }

            return Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在']);
        });
        $service = app(YdPayWithdrawalService::class);
        for ($click = 0; $click < 2; $click++) {
            try {
                $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Retry', true);
                $this->fail('Submission uncertainty or stale form must be reported.');
            } catch (\RuntimeException) {
                $this->assertSame(2, $request->payoutAttempts()->count());
            }
        }
        $this->assertNull($service->dispatch($request->fresh()));
        $this->assertSame('create_pending', $request->payoutAttempts()->latest('attempt_no')->firstOrFail()->gateway_status);
        $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
        $this->assertSame('18455.00', Wallet::query()->sole()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(1, $creates);
    }

    public function test_late_old_completion_during_recovery_query_blocks_new_attempt(): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $admin = $this->loginAdmin();
        $service = app(YdPayWithdrawalService::class);
        Http::fake(function () use ($service, $old) {
            $service->process($this->signed([...$this->payoutPayload($old->merchant_order_id, '2'), 'amount' => '27900051']), 'callback');

            return Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在']);
        });
        try {
            $service->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Retry', true);
            $this->fail('Concurrent completion must block recovery.');
        } catch (\RuntimeException) {
            $this->assertSame(1, $request->payoutAttempts()->count());
            $this->assertSame('completed', $request->fresh()->payout_status);
            $this->assertSame('120000.00', Wallet::query()->sole()->locked_balance);
            $this->assertSame(0, PaymentGatewayEvent::where('event_type', 'ydpay.payout.not_accepted_confirmed')->count());
        }
        Http::assertSentCount(1);
    }

    public function test_recovery_confirmation_and_new_attempt_are_rolled_back_together_on_invalid_bank(): void
    {
        [$request, $old] = $this->uncertainFractionalPayout();
        $request->update(['bank_code' => null]);
        $admin = $this->loginAdmin();
        $this->fakeNotAcceptedRetry($old->merchant_order_id);
        try {
            app(YdPayWithdrawalService::class)->retryNotAccepted($request, $admin, $old->merchant_order_id, 'Ticket 123', 'Retry', true);
            $this->fail('Invalid bank must block and roll back recovery.');
        } catch (\RuntimeException) {
            $this->assertSame(1, $request->payoutAttempts()->count());
            $this->assertSame($old->merchant_order_id, $request->fresh()->gateway_current_merchant_order_id);
            $this->assertNull(data_get($old->fresh()->provider_meta, 'not_accepted_confirmation'));
            $this->assertSame(0, PaymentGatewayEvent::where('event_type', 'ydpay.payout.not_accepted_confirmed')->count());
            $this->assertSame('420000.00', Wallet::query()->sole()->locked_balance);
        }
        Http::assertSentCount(1);
    }

    private function uncertainFractionalPayout(): array
    {
        [$request, $attempt] = $this->payout();
        $request->update(['net_amount' => '279000.51', 'gateway_meta' => [
            'ydpay_submission_error' => ['message' => 'Original create error', 'retCode' => '9999'],
        ]]);
        $attempt->update(['amount' => '279000.51', 'failure_reason' => 'Original create error', 'provider_response' => ['retCode' => '9999']]);

        return [$request, $attempt];
    }

    private function fakeNotAcceptedRetry(string $oldMerchantOrder): void
    {
        Http::fake(function ($http) use ($oldMerchantOrder) {
            if (str_ends_with($http->url(), '/apply')) {
                return Http::response($this->signed(['retCode' => '0', 'agentpayOrderId' => '123456789012346', 'gatewayId' => '22']));
            }
            if ($http['mchOrderNo'] === $oldMerchantOrder) {
                return Http::response(['retCode' => '9999', 'retMsg' => '代付订单不存在']);
            }

            return Http::response($this->signed([...$this->payoutPayload($http['mchOrderNo'], '1'), 'retCode' => '0', 'amount' => '27900100']));
        });
    }

    private function signed(array $payload): array
    {
        return [...$payload, 'sign' => app(YdPayGateway::class)->sign($payload)];
    }

    private function user(string $username = 'ydpay_user'): User
    {
        return User::query()->create(['name' => 'YDPAY User', 'username' => $username, 'password' => bcrypt('password'), 'status' => 'active']);
    }

    private function deposit(): RechargeRequest
    {
        return RechargeRequest::query()->create(['user_id' => $this->user()->id, 'amount' => '50000.00',
            'deposit_method' => 'gateway', 'gateway_provider' => 'ydpay', 'merchant_order_id' => '20261109001',
            'gateway_channel' => '19', 'gateway_currency' => 'vnd', 'status' => 'pending']);
    }

    private function payout(bool $withAttempt = true, string $order = '20261109002'): array
    {
        $user = $this->user($order === '20261109002' ? 'ydpay_user' : 'ydpay_user_'.$order);
        Wallet::query()->create(['user_id' => $user->id, 'type' => Wallet::TYPE_WITHDRAWABLE, 'balance' => '18455.00', 'locked_balance' => '420000.00']);
        $request = WithdrawRequest::query()->create(['user_id' => $user->id, 'amount' => '300000.00', 'net_amount' => '279000.00',
            'fee_amount' => '21000.00', 'status' => $withAttempt ? 'approved' : 'pending', 'approval_mode' => $withAttempt ? 'gateway_scheduled' : null,
            'gateway_provider' => 'ydpay', 'payout_status' => $withAttempt ? 'submitted' : null, 'gateway_release_at' => now(),
            'gateway_current_merchant_order_id' => $withAttempt ? $order : null, 'bank_name' => 'Vietcombank', 'bank_code' => '970436',
            'bank_account_name' => 'Test User', 'bank_account_no' => '00012345678', 'vip_level_snapshot' => 1,
            'min_withdraw_amount_snapshot' => 1, 'withdraw_fee_percent_snapshot' => 7]);
        if (! $withAttempt) {
            return [$request, null];
        }
        $attempt = $request->payoutAttempts()->create(['provider' => 'ydpay', 'attempt_no' => 1, 'merchant_order_id' => $order,
            'amount' => '279000.00', 'currency' => 'vnd', 'payment_channel' => '22', 'bank_name_snapshot' => 'Vietcombank',
            'bank_code_snapshot' => '44', 'bank_account_name_snapshot' => 'Test User', 'bank_account_no_snapshot' => '00012345678',
            'gateway_status' => 'create_pending']);

        return [$request, $attempt];
    }

    private function paidYdPayWithdrawal(bool $withDebit = true, string $order = '20261109002'): array
    {
        [$request, $attempt] = $this->payout(order: $order);
        if ($withDebit) {
            $this->recordReserve($request);
        }
        app(YdPayWithdrawalService::class)->process($this->payoutPayload($attempt->merchant_order_id, '2'), 'callback');

        return [$request->refresh(), $attempt->refresh()];
    }

    private function recordReserve(WithdrawRequest $request): WalletTransaction
    {
        return WalletTransaction::query()->create([
            'user_id' => $request->user_id, 'wallet_id' => Wallet::query()->where('user_id', $request->user_id)->sole()->id,
            'wallet_type' => Wallet::TYPE_WITHDRAWABLE, 'direction' => 'debit', 'type' => 'withdraw_request_locked',
            'amount' => $request->amount, 'balance_before' => '318455.00', 'balance_after' => '18455.00',
            'reference_type' => WithdrawRequest::class, 'reference_id' => $request->id,
        ]);
    }

    private function payoutPayload(string $merchantOrderId, string $status): array
    {
        return $this->signed(['agentpayOrderId' => $merchantOrderId === '20261109003' ? '123456789012347' : '123456789012346', 'mchOrderNo' => $merchantOrderId,
            'gatewayId' => '22', 'amount' => '27900000', 'fee' => '390600', 'status' => $status]);
    }

    private function manualReturnForm(string $providerOrderId): array
    {
        return [
            'provider_order_id' => $providerOrderId,
            'return_reference' => 'return-001',
            'returned_amount' => '279000',
            'proof_file' => UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\nYDPay receipt\n%%EOF"),
            'reason' => 'Provider confirmed the original payout was returned in full.',
        ];
    }
}
