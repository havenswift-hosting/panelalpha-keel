<?php

declare(strict_types=1);

namespace Tests\PanelAlpha;

use App\Domain\Extensions\ExtensionKind;
use App\Domain\Extensions\ExtensionRegistry;
use App\Domain\Provisioning\HonoursChosenOptions;
use App\Domain\Provisioning\LimitsPasswordCharacters;
use App\Domain\Provisioning\LinksToThePanel;
use App\Domain\Provisioning\ListsItsPlans;
use App\Domain\Provisioning\ProvisionResult;
use App\Domain\Provisioning\ProvisionRunner;
use App\Domain\Provisioning\SignsInToThePanel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/PanelAlphaCase.php';

final class ModuleTest extends PanelAlphaCase
{
    public function test_the_extension_loads_as_a_provisioning_module(): void
    {
        $rows = [];

        foreach (ExtensionRegistry::all() as $row) {
            $rows[$row->key] = $row;
        }

        self::assertTrue($rows['panelalpha']->isUsable(), (string) $rows['panelalpha']->error);
        self::assertSame(ExtensionKind::Provisioning, $rows['panelalpha']->kind);

        $module = $this->module();
        self::assertInstanceOf(ListsItsPlans::class, $module);
        self::assertInstanceOf(SignsInToThePanel::class, $module);
        self::assertInstanceOf(LinksToThePanel::class, $module);
        self::assertInstanceOf(HonoursChosenOptions::class, $module);
        self::assertSame(['websites'], $module->provisionKeys());
    }

    public function test_the_connection_test_reads_instances_with_the_token_on_port_8443(): void
    {
        $result = $this->module()->testConnection();

        self::assertTrue($result->successful, $result->message);
        $sent = $this->sent('GET', 'instances');
        self::assertCount(1, $sent);
        self::assertSame('Bearer pa-test-token', $sent[0]->header('Authorization')[0]);
        self::assertSame(['GET instances'], $this->sentPaths());
    }

    public function test_the_connection_test_reports_what_panelalpha_said(): void
    {
        $this->answer('GET instances', ['message' => 'Unauthenticated.'], 401);

        $result = $this->module()->testConnection();

        self::assertFalse($result->successful);
        self::assertSame(ProvisionResult::refused('x')->status, $result->status);
        self::assertStringContainsString('Unauthenticated.', $result->message);
    }

    public function test_an_answer_without_data_fails_the_connection_test(): void
    {
        $this->answer('GET instances', '<html>Welcome</html>');

        self::assertFalse($this->module()->testConnection()->successful);
    }

    public function test_the_port_and_scheme_come_from_the_server(): void
    {
        DB::table('servers')->where('id', $this->serverId)->update(['port' => 9443, 'secure' => false]);
        Http::fake(['http://pa.example.test:9443/*' => Http::response(['data' => []])]);

        self::assertTrue($this->module()->testConnection()->successful);
        Http::assertSent(static fn ($r): bool => $r->url() === 'http://pa.example.test:9443/api/admin/instances');
    }

    public function test_a_server_with_no_token_is_refused_and_nothing_is_sent(): void
    {
        DB::table('servers')->where('id', $this->serverId)->update(['credentials' => null]);

        $result = $this->module()->testConnection();

        self::assertFalse($result->successful);
        self::assertStringContainsString('no PanelAlpha API token', $result->message);
        self::assertSame([], $this->module()->plans());
        Http::assertNothingSent();
    }

    public function test_an_unreachable_panel_is_retried(): void
    {
        $this->down = true;

        $result = $this->module()->suspend($this->provisioned());

        self::assertFalse($result->successful);
        self::assertTrue($result->retryable);
        self::assertSame([], $this->module()->usage($this->provisioned()));
    }

    public function test_plans_are_listed_by_id_across_every_page(): void
    {
        $this->answer('GET plans', static fn ($request): array => str_contains($request->url(), 'page=2')
            ? ['data' => [['id' => 8, 'name' => 'Business']], 'meta' => ['last_page' => 2]]
            : ['data' => [['id' => 7, 'name' => 'Starter']], 'meta' => ['last_page' => 2]]);

        self::assertSame(['7' => 'Starter', '8' => 'Business'], $this->module()->plans());
        self::assertCount(2, $this->sent('GET', 'plans'));
        Http::assertSent(static fn ($r): bool => str_ends_with($r->url(), 'plans?per_page=100&page=1'));
    }

    public function test_plans_stop_at_a_short_page_when_no_last_page_is_given(): void
    {
        $this->answer('GET plans', ['data' => [['id' => 7, 'name' => 'Starter']]]);

        self::assertSame(['7' => 'Starter'], $this->module()->plans());
        self::assertCount(1, $this->sent('GET', 'plans'));
    }

    public function test_create_makes_a_user_and_a_service_and_records_both(): void
    {
        $result = $this->runTask('create');

        self::assertTrue($result?->successful, (string) $result?->message);

        $user = $this->sent('POST', 'users')[0]->data();
        self::assertSame('Ada', $user['first_name']);
        self::assertSame('Keen', $user['last_name']);
        self::assertSame('Keen Sites', $user['company_name']);
        self::assertSame('ada@example.test', $user['email']);
        self::assertNotSame('', $user['password']);

        self::assertSame([
            'plan_id' => 7, 'status' => 'active', 'instance_limit' => null, 'server_location' => null, 'hosting_account_config' => [],
        ], $this->sent('POST', 'users/9/services')[0]->data());

        $service = DB::table('services')->where('id', $this->serviceId)->first();
        self::assertSame(['service_id' => 41, 'user_id' => 9, 'username' => 'ada@example.test'], json_decode((string) $service->remote_id, true));
        self::assertSame('ada@example.test', $service->username);
        self::assertSame('active', $service->status);
    }

    public function test_the_password_panelalpha_gets_uses_only_symbols_its_own_module_uses(): void
    {
        self::assertInstanceOf(LimitsPasswordCharacters::class, $this->module());
        self::assertSame('/|~', $this->module()->symbolsToLeaveOut());
    }

    public function test_the_chosen_number_of_sites_is_the_instance_limit(): void
    {
        $result = $this->module()->create($this->request(['websites' => 5]));

        self::assertTrue($result->successful, $result->message);
        self::assertSame(5, $this->sent('POST', 'users/9/services')[0]['instance_limit']);
    }

    public function test_a_number_of_sites_panelalpha_cannot_take_is_refused_before_anything_is_sent(): void
    {
        foreach ([0, -1, 'many'] as $sites) {
            $result = $this->module()->create($this->request(['websites' => $sites]));

            self::assertFalse($result->successful);
            self::assertStringContainsString('1 or more', $result->message);
        }

        Http::assertNothingSent();
    }

    public function test_a_product_with_no_plan_is_refused(): void
    {
        foreach ([null, '', 'Starter', '0'] as $package) {
            $result = $this->module()->create($this->request([], $package));

            self::assertFalse($result->successful);
            self::assertStringContainsString('No PanelAlpha plan', $result->message);
        }

        Http::assertNothingSent();
    }

    public function test_create_on_a_service_that_has_one_already_is_done_and_sends_nothing(): void
    {
        $result = $this->module()->create($this->provisioned());

        self::assertTrue($result->successful);
        self::assertSame(ProvisionResult::alreadyDone('x')->status, $result->status);
        Http::assertNothingSent();
    }

    public function test_an_unlinked_user_with_the_same_email_is_never_taken_over(): void
    {
        $this->answer('GET users/email', ['data' => ['id' => 55, 'email' => 'ada@example.test']]);

        $result = $this->module()->create($this->request());

        self::assertFalse($result->successful);
        self::assertStringContainsString('PanelAlpha user 55 already has this email', $result->message);
        self::assertSame('email=ada%40example.test', parse_url($this->sent('GET', 'users/email')[0]->url(), PHP_URL_QUERY));
        self::assertSame(['GET users/email'], $this->sentPaths());
    }

    public function test_a_verified_email_links_an_existing_user_with_no_services(): void
    {
        $this->verifyEmail();
        $this->answer('GET users/email', ['data' => ['id' => 9, 'email' => 'Ada@Example.test']]);

        $result = $this->module()->create($this->request());

        self::assertTrue($result->successful, $result->message);
        self::assertSame([], $this->sent('POST', 'users'));
        self::assertTrue($result->data[ProvisionResult::PASSWORD_NOT_SET]);
        self::assertSame('Ada@Example.test', $result->data['username']);
    }

    public function test_a_verified_email_does_not_link_a_user_who_already_has_services(): void
    {
        $this->verifyEmail();
        $this->answer('GET users/email', ['data' => ['id' => 9, 'email' => 'ada@example.test']]);
        $this->answer('GET users/9/services', ['data' => [['id' => 12, 'status' => 'active']]]);

        $result = $this->module()->create($this->request());

        self::assertFalse($result->successful);
        self::assertStringContainsString('already has services', $result->message);
        self::assertSame([], $this->sent('POST', 'users/9/services'));
    }

    public function test_the_user_of_the_customers_other_service_on_this_server_is_used(): void
    {
        $this->service(['service_id' => 30, 'user_id' => 9, 'username' => 'ada@example.test']);

        $result = $this->module()->create($this->request());

        self::assertTrue($result->successful, $result->message);
        self::assertSame(['GET users/9', 'POST users/9/services'], $this->sentPaths());
        self::assertTrue($result->data[ProvisionResult::PASSWORD_NOT_SET]);
    }

    public function test_the_user_of_a_terminated_service_is_not_a_link(): void
    {
        DB::table('services')->where('id', $this->service(['service_id' => 30, 'user_id' => 9]))->update(['status' => 'terminated']);

        self::assertTrue($this->module()->create($this->request())->successful);
        self::assertSame(['GET users/email', 'POST users', 'POST users/9/services'], $this->sentPaths());
    }

    public function test_an_archived_user_is_not_reused(): void
    {
        $this->service(['service_id' => 30, 'user_id' => 9]);
        $this->answer('GET users/9', ['data' => ['id' => 9, 'email' => 'ada@example.test', 'deleted_at' => now()->toIso8601String()]]);

        $result = $this->module()->create($this->request());

        self::assertTrue($result->successful, $result->message);
        self::assertSame(['GET users/9', 'GET users/email', 'POST users', 'POST users/9/services'], $this->sentPaths());
        self::assertArrayNotHasKey(ProvisionResult::PASSWORD_NOT_SET, $result->data);
    }

    public function test_a_user_on_another_server_is_not_a_link(): void
    {
        $other = (int) DB::table('servers')->insertGetId([
            'tenant_id' => $this->tenantId, 'name' => 'wp2', 'module' => 'panelalpha', 'hostname' => 'pa2.example.test',
            'secure' => true, 'username' => 'api', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->service(['service_id' => 30, 'user_id' => 77], $other);

        self::assertTrue($this->module()->create($this->request())->successful);
        self::assertSame(['GET users/email', 'POST users', 'POST users/9/services'], $this->sentPaths());
    }

    public function test_services_linked_to_two_different_users_are_not_a_link(): void
    {
        $this->service(['service_id' => 31, 'user_id' => 9]);
        $this->service(['service_id' => 32, 'user_id' => 10]);

        self::assertTrue($this->module()->create($this->request())->successful);
        self::assertSame(['GET users/email', 'POST users', 'POST users/9/services'], $this->sentPaths());
    }

    public function test_a_user_made_for_a_refused_service_is_removed_again(): void
    {
        $this->answer('POST users/9/services', ['message' => 'The selected plan id is invalid.'], 422);

        $result = $this->module()->create($this->request());

        self::assertFalse($result->successful);
        self::assertFalse($result->retryable);
        self::assertStringContainsString('The selected plan id is invalid.', $result->message);
        self::assertCount(1, $this->sent('DELETE', 'users/9'));
    }

    public function test_a_panel_fault_on_the_service_keeps_the_user_and_is_retried(): void
    {
        $this->answer('POST users/9/services', ['message' => 'Server Error'], 500);

        $result = $this->module()->create($this->request());

        self::assertTrue($result->retryable);
        self::assertSame([], $this->sent('DELETE', 'users/9'));
    }

    public function test_a_refused_user_keeps_the_password_out_of_the_message(): void
    {
        $this->answer('POST users', ['message' => 'Password Pw-1234-abcd-EFGH is too weak'], 422);

        $result = $this->module()->create($this->request());

        self::assertFalse($result->successful);
        self::assertStringNotContainsString('Pw-1234-abcd-EFGH', $result->message);
    }

    public function test_suspend_and_unsuspend_address_the_users_service(): void
    {
        self::assertTrue($this->module()->suspend($this->provisioned())->successful);
        self::assertTrue($this->module()->unsuspend($this->provisioned())->successful);

        self::assertSame(['PUT users/9/services/41/suspend', 'PUT users/9/services/41/unsuspend'], $this->sentPaths());
    }

    public function test_suspending_a_suspended_service_is_already_done(): void
    {
        $this->answer('PUT users/9/services/41/suspend', ['message' => 'Service is already suspended'], 422);
        $this->answer('GET services/41', ['data' => ['id' => 41, 'status' => 'suspended']]);

        $result = $this->module()->suspend($this->provisioned());

        self::assertSame(ProvisionResult::alreadyDone('x')->status, $result->status);
    }

    public function test_a_suspend_panelalpha_refuses_is_reported(): void
    {
        $this->answer('PUT users/9/services/41/suspend', ['message' => 'No query results'], 404);

        $result = $this->module()->suspend($this->provisioned());

        self::assertFalse($result->successful);
        self::assertStringContainsString('No query results', $result->message);
    }

    public function test_unsuspending_an_active_service_is_already_done(): void
    {
        $this->answer('PUT users/9/services/41/unsuspend', ['message' => 'Service is not suspended'], 422);

        self::assertSame(ProvisionResult::alreadyDone('x')->status, $this->module()->unsuspend($this->provisioned())->status);
    }

    public function test_a_service_with_nothing_recorded_is_refused(): void
    {
        foreach (['suspend', 'unsuspend', 'terminate', 'panelLogin'] as $method) {
            $result = $this->module()->{$method}($this->request());

            self::assertFalse($result->successful, $method);
            self::assertStringContainsString('no PanelAlpha user and service recorded', $result->message);
        }

        Http::assertNothingSent();
    }

    public function test_terminate_deletes_the_service_and_the_user_left_with_none(): void
    {
        $result = $this->module()->terminate($this->provisioned());

        self::assertTrue($result->successful, $result->message);
        self::assertSame(['force_termination' => true], $this->sent('DELETE', 'services/41')[0]->data());
        self::assertSame(['GET services/41/stats', 'DELETE services/41', 'GET users/9/services', 'DELETE users/9'], $this->sentPaths());
    }

    public function test_terminate_keeps_a_user_who_has_other_services(): void
    {
        $this->answer('GET users/9/services', ['data' => [['id' => 12]]]);

        self::assertTrue($this->module()->terminate($this->provisioned())->successful);
        self::assertSame([], $this->sent('DELETE', 'users/9'));
    }

    public function test_terminate_deletes_the_instances_an_older_panel_lists_first(): void
    {
        $this->answer('GET services/41/stats', ['data' => ['active_instances' => [['id' => 501], ['id' => 502]]]]);
        $this->answer('DELETE instances/501', ['data' => []]);
        $this->answer('DELETE instances/502', ['data' => []]);

        self::assertTrue($this->module()->terminate($this->provisioned())->successful);
        self::assertSame(['GET services/41/stats', 'DELETE instances/501', 'DELETE instances/502', 'DELETE services/41', 'GET users/9/services', 'DELETE users/9'], $this->sentPaths());
    }

    public function test_terminating_a_service_already_gone_is_done(): void
    {
        $this->answer('DELETE services/41', ['message' => 'No query results'], 404);
        $this->answer('GET users/9/services', ['message' => 'No query results'], 404);

        $result = $this->module()->terminate($this->provisioned());

        self::assertSame(ProvisionResult::alreadyDone('x')->status, $result->status);
        self::assertSame([], $this->sent('DELETE', 'users/9'));
    }

    public function test_a_terminate_the_panel_fails_is_retried(): void
    {
        $this->answer('DELETE services/41', ['message' => 'Server Error'], 500);

        $result = $this->module()->terminate($this->provisioned());

        self::assertTrue($result->retryable);
        self::assertSame([], $this->sent('DELETE', 'users/9'));
    }

    public function test_change_plan_sends_the_plan_and_the_chosen_sites(): void
    {
        $result = $this->module()->changePackage($this->provisioned(['websites' => '3']), '8');

        self::assertTrue($result->successful, $result->message);
        self::assertSame(['plan_id' => 8, 'instance_limit' => 3, 'hosting_account_config' => []], $this->sent('PUT', 'users/9/services/41/change-plan')[0]->data());
    }

    public function test_change_plan_to_something_that_is_not_a_plan_id_is_refused(): void
    {
        $result = $this->module()->changePackage($this->provisioned(), 'Business');

        self::assertFalse($result->successful);
        Http::assertNothingSent();
    }

    public function test_change_password_is_not_supported(): void
    {
        $result = $this->module()->changePassword($this->provisioned(), 'new-Password-1');

        self::assertFalse($result->successful);
        self::assertSame(ProvisionResult::notSupported('x')->status, $result->status);
        Http::assertNothingSent();
    }

    public function test_sign_in_asks_for_a_token_and_builds_the_link(): void
    {
        $result = $this->module()->panelLogin($this->provisioned());

        self::assertTrue($result->successful, $result->message);
        self::assertSame('https://panel.example.test/sso-login?token=abc123', $result->data['url']);
        self::assertCount(1, $this->sent('POST', 'users/9/sso-token'));
    }

    public function test_sign_in_refuses_an_answer_that_is_not_a_web_link(): void
    {
        foreach ([['url' => 'javascript:alert(1)', 'token' => 'a'], ['url' => 'https://panel.example.test', 'token' => ''], []] as $data) {
            $this->answer('POST users/9/sso-token', ['data' => $data]);

            self::assertFalse($this->module()->panelLogin($this->provisioned())->successful);
        }
    }

    public function test_usage_reports_disk_and_bandwidth_in_their_units(): void
    {
        self::assertSame(['disk_gb' => 2.5, 'bandwidth_mb' => 300.0], $this->module()->usage($this->provisioned()));

        DB::table('services')->where('id', $this->serviceId)->update(['remote_id' => json_encode(['service_id' => 41, 'user_id' => 9])]);
        $usage = app(ProvisionRunner::class)->usageFor($this->serviceId);

        self::assertSame(2560, $usage['disk_mb']);
        self::assertSame(300, $usage['bandwidth_mb']);
        self::assertNull($usage['disk_limit_mb']);
    }

    public function test_usage_is_empty_when_panelalpha_cannot_say(): void
    {
        $this->answer('GET services/41/stats', ['message' => 'No query results'], 404);

        self::assertSame([], $this->module()->usage($this->provisioned()));
        self::assertSame([], $this->module()->usage($this->request()));
    }

    public function test_the_panel_address_is_the_servers_sign_in_address(): void
    {
        self::assertNull($this->module()->panelAddress(['service_id' => 41]));

        DB::table('servers')->where('id', $this->serverId)->update(['settings' => json_encode(['module_settings' => ['login_url' => 'https://panel.example.test']])]);

        self::assertSame('https://panel.example.test', $this->module()->panelAddress(['service_id' => 41]));
        Http::assertNothingSent();
    }
}
