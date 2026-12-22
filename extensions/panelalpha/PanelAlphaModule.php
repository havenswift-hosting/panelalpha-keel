<?php

declare(strict_types=1);

namespace Keel\Extensions\panelalpha;

use App\Domain\Provisioning\HonoursChosenOptions;
use App\Domain\Provisioning\LimitsPasswordCharacters;
use App\Domain\Provisioning\LinksToThePanel;
use App\Domain\Provisioning\ListsItsPlans;
use App\Domain\Provisioning\ProvisioningModule;
use App\Domain\Provisioning\ProvisionRequest;
use App\Domain\Provisioning\ProvisionResult;
use App\Domain\Provisioning\Server;
use App\Domain\Provisioning\SignsInToThePanel;
use App\Domain\Refusal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

final class PanelAlphaModule implements ProvisioningModule, ListsItsPlans, SignsInToThePanel, LinksToThePanel, HonoursChosenOptions, LimitsPasswordCharacters
{
    public function __construct(private readonly Server $server)
    {
    }

    public function key(): string
    {
        return 'panelalpha';
    }

    public function displayName(): string
    {
        return 'PanelAlpha';
    }

    public function testConnection(): ProvisionResult
    {
        return $this->attempt(function (PanelAlphaApi $api): ProvisionResult {
            $answer = $api->get('instances');

            if (PanelAlphaApi::ok($answer) && is_array(PanelAlphaApi::data($answer))) {
                return ProvisionResult::succeeded('Connected to PanelAlpha.');
            }

            return $this->failed($answer, 'PanelAlpha refused the connection test');
        });
    }

    public function plans(): array
    {
        if (! $this->server->hasToken()) {
            return [];
        }

        try {
            $plans = (new PanelAlphaApi($this->server))->all('plans');
        } catch (ConnectionException | Refusal) {
            return [];
        }

        $out = [];

        foreach ($plans ?? [] as $plan) {
            if (is_array($plan) && isset($plan['id'])) {
                $out[(string) $plan['id']] = (string) ($plan['name'] ?? $plan['id']);
            }
        }

        return $out;
    }

    public function provisionKeys(): array
    {
        return ['websites'];
    }

    public function symbolsToLeaveOut(): string
    {
        return '/|~';
    }

    public function panelAddress(array $identifiers): ?string
    {
        $address = $this->server->moduleSetting('login_url');

        return $address !== '' ? $address : null;
    }

    public function create(ProvisionRequest $request): ProvisionResult
    {
        $serviceId = (int) ($request->options['service_id'] ?? 0);

        if ($serviceId > 0) {
            return ProvisionResult::alreadyDone('This service already has PanelAlpha service ' . $serviceId . '.', [
                'service_id' => $serviceId,
                'user_id'    => (int) ($request->options['user_id'] ?? 0),
            ]);
        }

        $planId = self::positive($request->package);

        if ($planId === null) {
            return ProvisionResult::refused('No PanelAlpha plan is set for this product. Choose one on the product.');
        }

        $email = trim((string) $request->email);

        if ($email === '') {
            return ProvisionResult::refused('The customer has no email address for the PanelAlpha user.');
        }

        [$limit, $limitError] = $this->instanceLimit($request);

        if ($limitError !== null) {
            return ProvisionResult::refused($limitError);
        }

        return $this->attempt(function (PanelAlphaApi $api) use ($request, $planId, $email, $limit): ProvisionResult {
            $client = DB::table('services')->join('clients', 'clients.id', '=', 'services.client_id')
                ->where('services.id', $request->serviceId)
                ->first(['clients.id', 'clients.company_name']);
            $clientId = (int) ($client->id ?? 0);

            [$user, $refusal] = $this->ownerFor($api, $email, $clientId, $request->serviceId);

            if ($refusal !== null) {
                return $refusal;
            }

            $madeUser = false;

            if ($user === null) {
                $answer = $api->send('POST', 'users', [
                    'first_name'   => (string) $request->firstName,
                    'last_name'    => (string) $request->lastName,
                    'company_name' => (string) ($client->company_name ?? ''),
                    'email'        => $email,
                    'password'     => (string) $request->password,
                ]);
                $user = PanelAlphaApi::data($answer);

                if (! PanelAlphaApi::ok($answer) || ! is_array($user) || self::positive($user['id'] ?? null) === null) {
                    return $this->failed($answer, 'PanelAlpha did not create the user')->withoutSecret($request->password);
                }

                $madeUser = true;
            }

            $userId = (int) $user['id'];
            $answer = $api->send('POST', 'users/' . $userId . '/services', [
                'plan_id'                => $planId,
                'status'                 => 'active',
                'instance_limit'         => $limit,
                'server_location'        => null,
                'hosting_account_config' => [],
            ], PanelAlphaApi::CREATE_TIMEOUT);
            $service = PanelAlphaApi::data($answer);

            if (! PanelAlphaApi::ok($answer) || ! is_array($service) || self::positive($service['id'] ?? null) === null) {
                if ($madeUser && $answer['status'] < 500) {
                    $api->send('DELETE', 'users/' . $userId);
                }

                return $this->failed($answer, 'PanelAlpha did not create the service');
            }

            return ProvisionResult::succeeded('PanelAlpha service ' . (int) $service['id'] . ' created for user ' . $userId . '.', [
                'service_id' => (int) $service['id'],
                'user_id'    => $userId,
                'username'   => (string) ($user['email'] ?? $email),
            ] + ($madeUser ? [] : [ProvisionResult::PASSWORD_NOT_SET => true]));
        });
    }

    public function suspend(ProvisionRequest $request, string $reason = ''): ProvisionResult
    {
        return $this->onService($request, function (PanelAlphaApi $api, int $userId, int $serviceId): ProvisionResult {
            $answer = $api->send('PUT', 'users/' . $userId . '/services/' . $serviceId . '/suspend');

            if (PanelAlphaApi::ok($answer)) {
                return ProvisionResult::succeeded('PanelAlpha service suspended.');
            }

            return $this->statusOf($api, $serviceId) === 'suspended'
                ? ProvisionResult::alreadyDone('The PanelAlpha service was already suspended.')
                : $this->failed($answer, 'PanelAlpha did not suspend the service');
        });
    }

    public function unsuspend(ProvisionRequest $request): ProvisionResult
    {
        return $this->onService($request, function (PanelAlphaApi $api, int $userId, int $serviceId): ProvisionResult {
            $answer = $api->send('PUT', 'users/' . $userId . '/services/' . $serviceId . '/unsuspend');

            if (PanelAlphaApi::ok($answer)) {
                return ProvisionResult::succeeded('PanelAlpha service unsuspended.');
            }

            return $this->statusOf($api, $serviceId) === 'active'
                ? ProvisionResult::alreadyDone('The PanelAlpha service was already active.')
                : $this->failed($answer, 'PanelAlpha did not unsuspend the service');
        });
    }

    public function terminate(ProvisionRequest $request): ProvisionResult
    {
        return $this->onService($request, function (PanelAlphaApi $api, int $userId, int $serviceId): ProvisionResult {
            $stats = PanelAlphaApi::data($api->get('services/' . $serviceId . '/stats'));

            // A panel that lists the active instances here needs them deleted before the service.
            if (is_array($stats) && is_array($stats['active_instances'] ?? null)) {
                foreach ($stats['active_instances'] as $instance) {
                    if (is_array($instance) && self::positive($instance['id'] ?? null) !== null) {
                        $api->send('DELETE', 'instances/' . (int) $instance['id']);
                    }
                }
            }

            $answer = $api->send('DELETE', 'services/' . $serviceId, ['force_termination' => true]);

            if (! PanelAlphaApi::ok($answer) && $answer['status'] !== 404) {
                return $this->failed($answer, 'PanelAlpha did not delete the service');
            }

            $left = $api->get('users/' . $userId . '/services');

            if (PanelAlphaApi::ok($left) && PanelAlphaApi::data($left) === []) {
                $api->send('DELETE', 'users/' . $userId);
            }

            return $answer['status'] === 404
                ? ProvisionResult::alreadyDone('The PanelAlpha service was already gone.')
                : ProvisionResult::succeeded('PanelAlpha service deleted.');
        });
    }

    public function changePackage(ProvisionRequest $request, string $package): ProvisionResult
    {
        $planId = self::positive($package);

        if ($planId === null) {
            return ProvisionResult::refused('"' . $package . '" is not a PanelAlpha plan. Choose one on the product.');
        }

        [$limit, $limitError] = $this->instanceLimit($request);

        if ($limitError !== null) {
            return ProvisionResult::refused($limitError);
        }

        return $this->onService($request, function (PanelAlphaApi $api, int $userId, int $serviceId) use ($planId, $limit): ProvisionResult {
            $answer = $api->send('PUT', 'users/' . $userId . '/services/' . $serviceId . '/change-plan', [
                'plan_id'                => $planId,
                'instance_limit'         => $limit,
                'hosting_account_config' => [],
            ]);

            return PanelAlphaApi::ok($answer)
                ? ProvisionResult::succeeded('PanelAlpha service moved to plan ' . $planId . '.')
                : $this->failed($answer, 'PanelAlpha did not change the plan');
        });
    }

    public function changePassword(ProvisionRequest $request, string $password): ProvisionResult
    {
        return ProvisionResult::notSupported('PanelAlpha users change their password in PanelAlpha.');
    }

    public function panelLogin(ProvisionRequest $request, ?string $userIp = null, ?string $shortcut = null): ProvisionResult
    {
        return $this->onService($request, function (PanelAlphaApi $api, int $userId): ProvisionResult {
            $answer = $api->send('POST', 'users/' . $userId . '/sso-token');
            $data   = PanelAlphaApi::data($answer);
            $base   = is_array($data) ? rtrim((string) ($data['url'] ?? ''), '/') : '';
            $token  = is_array($data) ? (string) ($data['token'] ?? '') : '';

            if (! PanelAlphaApi::ok($answer) || $token === '' || preg_match('#^https?://#i', $base) !== 1) {
                return $this->failed($answer, 'PanelAlpha did not issue a sign-in link');
            }

            return ProvisionResult::succeeded('Signed in to PanelAlpha.', ['url' => $base . '/sso-login?token=' . rawurlencode($token)]);
        });
    }

    /** Disk in use and the month's bandwidth, for Keel's usage readings. */
    public function usage(ProvisionRequest $request): array
    {
        $serviceId = (int) ($request->options['service_id'] ?? 0);

        if ($serviceId <= 0 || ! $this->server->hasToken()) {
            return [];
        }

        try {
            $stats = PanelAlphaApi::data((new PanelAlphaApi($this->server))->get('services/' . $serviceId . '/stats'));
        } catch (ConnectionException | Refusal) {
            return [];
        }

        $usage = [];

        foreach (['disk_usage' => 'disk_gb', 'bandwidth' => 'bandwidth_mb'] as $from => $to) {
            if (is_array($stats) && is_numeric($stats[$from] ?? null)) {
                $usage[$to] = (float) $stats[$from];
            }
        }

        return $usage;
    }

    /** The PanelAlpha user to own the service and any refusal; a null user with no refusal means make a new one. */
    private function ownerFor(PanelAlphaApi $api, string $email, int $clientId, int $serviceId): array
    {
        $linked = $this->linkedUserId($clientId, $serviceId);

        if ($linked !== null) {
            $answer = $api->get('users/' . $linked);
            $user   = PanelAlphaApi::data($answer);

            if (PanelAlphaApi::ok($answer) && is_array($user) && self::positive($user['id'] ?? null) !== null && ($user['deleted_at'] ?? null) === null) {
                return [$user, null];
            }

            if ($answer['status'] >= 500) {
                return [null, $this->failed($answer, 'PanelAlpha did not answer for user ' . $linked)];
            }
        }

        $answer = $api->get('users/email?email=' . rawurlencode($email));
        $user   = PanelAlphaApi::data($answer);

        if (! PanelAlphaApi::ok($answer) && $answer['status'] !== 404) {
            return [null, $this->failed($answer, 'PanelAlpha did not answer the user search')];
        }

        if (! is_array($user) || self::positive($user['id'] ?? null) === null) {
            return [null, null];
        }

        $id = (int) $user['id'];

        if (! $this->verifiedOwnerEmail($clientId, (string) ($user['email'] ?? $email))) {
            return [null, ProvisionResult::refused('PanelAlpha user ' . $id . ' already has this email and is not linked to this customer. Verify the customer\'s email address in Keel, then provision again.')];
        }

        $services = $api->get('users/' . $id . '/services');

        if (! PanelAlphaApi::ok($services)) {
            return [null, $this->failed($services, 'PanelAlpha did not list the services of user ' . $id)];
        }

        if (PanelAlphaApi::data($services) !== []) {
            return [null, ProvisionResult::refused('PanelAlpha user ' . $id . ' has this email and already has services that no service in Keel records. Check them in PanelAlpha before provisioning again.')];
        }

        return [$user, null];
    }

    /** The one PanelAlpha user this customer's other services on this server use, terminated ones aside, or null. */
    private function linkedUserId(int $clientId, int $serviceId): ?int
    {
        if ($clientId <= 0) {
            return null;
        }

        $ids = [];

        foreach (DB::table('services')->where('client_id', $clientId)->where('server_id', $this->server->id)
            ->where('id', '!=', $serviceId)->where('status', '!=', 'terminated')->whereNotNull('remote_id')->pluck('remote_id') as $remote) {
            $id = self::positive((json_decode((string) $remote, true) ?: [])['user_id'] ?? null);

            if ($id !== null) {
                $ids[$id] = true;
            }
        }

        return count($ids) === 1 ? (int) array_key_first($ids) : null;
    }

    private function verifiedOwnerEmail(int $clientId, string $email): bool
    {
        return $clientId > 0 && DB::table('client_users')
            ->join('client_user_permissions', 'client_user_permissions.client_user_id', '=', 'client_users.id')
            ->where('client_user_permissions.client_id', $clientId)
            ->where('client_user_permissions.is_owner', true)
            ->whereRaw('LOWER(client_users.email) = ?', [mb_strtolower(trim($email))])
            ->whereNotNull('client_users.email_verified_at')
            ->exists();
    }

    /** The number of sites the customer chose, or null for the plan's own, and any refusal. */
    private function instanceLimit(ProvisionRequest $request): array
    {
        $chosen = $request->options['websites'] ?? null;

        if ($chosen === null || $chosen === '') {
            return [null, null];
        }

        $limit = self::positive($chosen);

        return $limit !== null
            ? [$limit, null]
            : [null, 'PanelAlpha takes a number of sites of 1 or more, and this service has ' . $chosen . '. Change the option value.'];
    }

    private function statusOf(PanelAlphaApi $api, int $serviceId): string
    {
        $service = PanelAlphaApi::data($api->get('services/' . $serviceId));

        return is_array($service) ? (string) ($service['status'] ?? '') : '';
    }

    private function failed(array $answer, string $what): ProvisionResult
    {
        $message = PanelAlphaApi::message($answer, $what);

        return $answer['status'] >= 500 ? ProvisionResult::unreachable($message) : ProvisionResult::refused($message);
    }

    private function onService(ProvisionRequest $request, callable $work): ProvisionResult
    {
        $userId    = (int) ($request->options['user_id'] ?? 0);
        $serviceId = (int) ($request->options['service_id'] ?? 0);

        if ($userId <= 0 || $serviceId <= 0) {
            return ProvisionResult::refused('This service has no PanelAlpha user and service recorded.');
        }

        return $this->attempt(fn (PanelAlphaApi $api): ProvisionResult => $work($api, $userId, $serviceId));
    }

    private function attempt(callable $work): ProvisionResult
    {
        if (! $this->server->hasToken()) {
            return ProvisionResult::refused('This server has no PanelAlpha API token. Enter it on the server screen.');
        }

        try {
            return $work(new PanelAlphaApi($this->server));
        } catch (ConnectionException $e) {
            return ProvisionResult::unreachable('PanelAlpha could not be reached: ' . $e->getMessage());
        } catch (Refusal $e) {
            return ProvisionResult::refused($e->getMessage());
        }
    }

    private static function positive(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $value = trim((string) $value);

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }
}
