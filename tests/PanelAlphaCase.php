<?php

declare(strict_types=1);

namespace Tests\PanelAlpha;

use App\Domain\Extensions\ExtensionRegistry;
use App\Domain\Provisioning\ProvisioningModule;
use App\Domain\Provisioning\ProvisionRequest;
use App\Domain\Provisioning\ProvisionResult;
use App\Domain\Provisioning\ProvisionRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class PanelAlphaCase extends TestCase
{
    use RefreshDatabase;

    protected const PA = 'https://pa.example.test:8443/api/admin/';

    protected int $tenantId;
    protected int $clientId;
    protected int $userId;
    protected int $serverId;
    protected int $productId;
    protected int $serviceId;

    /** Answers for PanelAlpha requests, keyed by "METHOD path" with the query left off; a closure is given the request. */
    protected array $pa = [];

    /** When true every PanelAlpha request fails to connect. */
    protected bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantId = (int) DB::table('tenants')->insertGetId([
            'name' => 'Host', 'slug' => 'host', 'country' => 'GB', 'base_currency' => 'GBP',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        config([
            'platform.tenant_id'                    => $this->tenantId,
            'platform.provisioning.safe_mode'       => false,
            'platform.provisioning.allow_servers'   => [],
            'platform.provisioning.allow_clients'   => [],
            'platform.provisioning.blocked_actions' => [],
        ]);

        $this->grantLicence([], $this->tenantId);

        $this->clientId = (int) DB::table('clients')->insertGetId([
            'tenant_id' => $this->tenantId, 'first_name' => 'Ada', 'last_name' => 'Keen', 'company_name' => 'Keen Sites',
            'email' => 'ada@example.test', 'country' => 'GB', 'currency' => 'GBP', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->userId = (int) DB::table('client_users')->insertGetId([
            'tenant_id' => $this->tenantId, 'first_name' => 'Ada', 'last_name' => 'Keen', 'email' => 'ada@example.test',
            'password' => Hash::make('x'), 'email_verified_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('client_user_permissions')->insert([
            'client_user_id' => $this->userId, 'client_id' => $this->clientId, 'is_owner' => true,
            'permissions' => json_encode(['*']), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->serverId = (int) DB::table('servers')->insertGetId([
            'tenant_id' => $this->tenantId, 'name' => 'wp1', 'module' => 'panelalpha',
            'hostname' => 'pa.example.test', 'secure' => true, 'username' => 'api',
            'credentials' => Crypt::encryptString('pa-test-token'), 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->productId = (int) DB::table('products')->insertGetId([
            'tenant_id' => $this->tenantId, 'name' => 'WordPress Starter', 'kind' => 'hosting',
            'provision_module' => 'panelalpha', 'module_settings' => json_encode(['package' => '7']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->serviceId = $this->service();

        config()->set('platform.extensions.path', $this->signedCopyOf(dirname(__DIR__) . '/extensions', 'extension'));
        ExtensionRegistry::forget();

        $this->fakePanel();
    }

    protected function service(?array $identifiers = null, ?int $serverId = null): int
    {
        return (int) DB::table('services')->insertGetId([
            'tenant_id' => $this->tenantId, 'client_id' => $this->clientId,
            'product_id' => $this->productId, 'server_id' => $serverId ?? $this->serverId,
            'label' => 'ada.example.test', 'currency' => 'GBP', 'recurring_minor' => 1000,
            'cycle_count' => 1, 'cycle_unit' => 'month', 'status' => $identifiers === null ? 'pending' : 'active',
            'remote_id' => $identifiers === null ? null : json_encode($identifiers),
            'registered_on' => now()->toDateString(), 'next_due_on' => now()->addMonth()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function module(): ProvisioningModule
    {
        return ProvisionRunner::moduleForServerId($this->serverId);
    }

    protected function request(array $options = [], ?string $package = '7', string $email = 'ada@example.test'): ProvisionRequest
    {
        return new ProvisionRequest(
            serviceId: $this->serviceId, domain: 'ada.example.test', username: 'adaexamp',
            password: 'Pw-1234-abcd-EFGH', package: $package, email: $email,
            firstName: 'Ada', lastName: 'Keen', options: $options,
        );
    }

    protected function provisioned(array $more = []): ProvisionRequest
    {
        return $this->request($more + ['service_id' => 41, 'user_id' => 9]);
    }

    protected function runTask(string $action): ?ProvisionResult
    {
        $taskId = (int) DB::table('provision_tasks')->insertGetId([
            'tenant_id' => $this->tenantId, 'service_id' => $this->serviceId, 'server_id' => $this->serverId,
            'action' => $action, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return app(ProvisionRunner::class)->runTask($taskId);
    }

    protected function verifyEmail(): void
    {
        DB::table('client_users')->where('id', $this->userId)->update(['email_verified_at' => now()]);
    }

    protected function answer(string $key, mixed $body, int $status = 200): void
    {
        $this->pa[$key] = [$body, $status];
    }

    /** @return list<Request> */
    protected function sent(string $method, string $path): array
    {
        return Http::recorded(static fn (Request $r): bool => $r->method() === $method
            && strtok($r->url(), '?') === self::PA . $path)->map(static fn (array $pair): Request => $pair[0])->values()->all();
    }

    protected function sentPaths(): array
    {
        return Http::recorded()->map(static fn (array $pair): string => $pair[0]->method() . ' ' . substr((string) strtok($pair[0]->url(), '?'), strlen(self::PA)))->values()->all();
    }

    private function fakePanel(): void
    {
        $this->answer('GET instances', ['data' => []]);
        $this->answer('GET plans', ['data' => [['id' => 7, 'name' => 'Starter'], ['id' => 8, 'name' => 'Business']], 'meta' => ['last_page' => 1]]);
        $this->answer('GET users/email', ['data' => null]);
        $this->answer('POST users', ['data' => ['id' => 9, 'email' => 'ada@example.test']]);
        $this->answer('GET users/9', ['data' => ['id' => 9, 'email' => 'ada@example.test']]);
        $this->answer('GET users/9/services', ['data' => []]);
        $this->answer('POST users/9/services', ['data' => ['id' => 41, 'user_id' => 9, 'plan_id' => 7, 'status' => 'active']]);
        $this->answer('GET services/41', ['data' => ['id' => 41, 'status' => 'active']]);
        $this->answer('PUT users/9/services/41/suspend', ['data' => []]);
        $this->answer('PUT users/9/services/41/unsuspend', ['data' => []]);
        $this->answer('PUT users/9/services/41/change-plan', ['data' => []]);
        $this->answer('GET services/41/stats', ['data' => ['active_instances' => 2, 'remote_backups_size' => 1.5, 'disk_usage' => 2.5, 'visitors' => 120, 'bandwidth' => 300]]);
        $this->answer('DELETE services/41', ['data' => []]);
        $this->answer('DELETE users/9', ['data' => []]);
        $this->answer('POST users/9/sso-token', ['data' => ['url' => 'https://panel.example.test/', 'token' => 'abc123']]);

        Http::fake([
            'pa.example.test:8443/*' => function (Request $request) {
                if ($this->down) {
                    throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
                }

                $key = $request->method() . ' ' . substr((string) strtok($request->url(), '?'), strlen(self::PA));

                if (isset($this->pa[$key])) {
                    [$body, $status] = $this->pa[$key];

                    if ($body instanceof \Closure) {
                        return Http::response($body($request), $status);
                    }

                    return is_string($body) ? Http::response($body, $status, ['Content-Type' => 'text/html']) : Http::response($body, $status);
                }

                return Http::response(['message' => 'not faked: ' . $key], 599);
            },
        ]);
    }
}
