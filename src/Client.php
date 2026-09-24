<?php

declare(strict_types=1);

namespace Keboola\ManageApi;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use InvalidArgumentException;
use Keboola\ManageApi\Auth\AuthenticationStrategyInterface;
use Keboola\ManageApi\Auth\KubernetesServiceAccountTokenAuthenticationStrategy;
use Keboola\ManageApi\Auth\ManageApiTokenAuthenticationStrategy;
use Keboola\ManageApi\Auth\StaticJwtAuthenticationStrategy;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

class Client
{
    private string $apiUrl;

    private AuthenticationStrategyInterface $authenticationStrategy;

    private int $backoffMaxTries = 10;

    private string $userAgent = 'Keboola Manage API PHP Client';

    private mixed $handler = null;

    private int|float|null $timeout = null;

    private int|float|null $connectTimeout = null;

    /** @var list<callable> */
    private array $middlewares = [];

    /**
     * @var GuzzleClient
     */
    private GuzzleClient $client;

    /**
     * Clients accept an array of constructor parameters.
     *
     * Client configuration settings include the following options:
     *  - url - API URL
     *  - token - Keboola Manage api token
     *  - jwtToken - static JWT token sent as X-Kubernetes-Authorization
     *  - kubernetesTokenPath - path to projected Kubernetes service account JWT token
     *  - authStrategy - custom authentication strategy
     *  - backoffMaxTries - backoff maximum retries count
     *  - timeout - total request timeout in seconds (int|float); unset keeps Guzzle's default of no timeout
     *  - connect_timeout - connection timeout in seconds (int|float); unset keeps Guzzle's default of no timeout
     *  - handler - custom Guzzle handler (callable); useful for testing with MockHandler
     *  - middlewares - list of additional Guzzle middlewares (list<callable>)
     *
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $this->authenticationStrategy = $this->createAuthenticationStrategy($config);

        if (isset($config['userAgent'])) {
            $this->userAgent .= ' ' . $config['userAgent'];
        }

        if (!isset($config['url'])) {
            throw new InvalidArgumentException('url must be set');
        }
        $this->apiUrl = $config['url'];

        if (isset($config['backoffMaxTries'])) {
            $this->backoffMaxTries = (int) $config['backoffMaxTries'];
        }
        if (isset($config['timeout'])) {
            $this->timeout = $this->validateTimeout($config['timeout'], 'timeout');
        }
        if (isset($config['connect_timeout'])) {
            $this->connectTimeout = $this->validateTimeout($config['connect_timeout'], 'connect_timeout');
        }
        if (isset($config['handler'])) {
            if (!is_callable($config['handler'])) {
                throw new InvalidArgumentException('handler must be callable or null');
            }
            $this->handler = $config['handler'];
        }
        if (isset($config['middlewares'])) {
            if (!is_array($config['middlewares'])) {
                throw new InvalidArgumentException('middlewares must be an array of callables');
            }

            $middlewares = array_values($config['middlewares']);
            foreach ($middlewares as $middleware) {
                if (!is_callable($middleware)) {
                    throw new InvalidArgumentException('middlewares must contain only callables');
                }
            }

            $this->middlewares = $middlewares;
        }
        $this->initClient();
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createAuthenticationStrategy(array $config): AuthenticationStrategyInterface
    {
        $enabledOptions = array_filter([
            'token' => array_key_exists('token', $config) && $config['token'] !== null,
            'jwtToken' => array_key_exists('jwtToken', $config) && $config['jwtToken'] !== null,
            'kubernetesTokenPath' => array_key_exists('kubernetesTokenPath', $config) && $config['kubernetesTokenPath'] !== null,
            'authStrategy' => array_key_exists('authStrategy', $config) && $config['authStrategy'] !== null,
        ]);

        if (count($enabledOptions) !== 1) {
            throw new InvalidArgumentException(
                'Exactly one authentication option must be set: token, jwtToken, kubernetesTokenPath, or authStrategy',
            );
        }

        if (isset($config['authStrategy'])) {
            if (!$config['authStrategy'] instanceof AuthenticationStrategyInterface) {
                throw new InvalidArgumentException('authStrategy must implement AuthenticationStrategyInterface');
            }

            return $config['authStrategy'];
        }

        if (isset($config['jwtToken'])) {
            if (!is_string($config['jwtToken'])) {
                throw new InvalidArgumentException('jwtToken must be a string');
            }
            return new StaticJwtAuthenticationStrategy($config['jwtToken']);
        }

        if (isset($config['kubernetesTokenPath'])) {
            if (!is_string($config['kubernetesTokenPath'])) {
                throw new InvalidArgumentException('kubernetesTokenPath must be a string');
            }
            return new KubernetesServiceAccountTokenAuthenticationStrategy($config['kubernetesTokenPath']);
        }

        if (!is_string($config['token'])) {
            throw new InvalidArgumentException('token must be a string');
        }
        return new ManageApiTokenAuthenticationStrategy($config['token']);
    }

    private function initClient(): void
    {
        $handlerStack = HandlerStack::create($this->handler);
        $handlerStack->push(Middleware::retry(
            $this->createDefaultDecider($this->backoffMaxTries),
            $this->createExponentialDelay(),
        ));
        foreach ($this->middlewares as $middleware) {
            $handlerStack->push($middleware);
        }

        $guzzleConfig = [
            'base_uri' => $this->apiUrl,
            'handler' => $handlerStack,
        ];
        if ($this->timeout !== null) {
            $guzzleConfig['timeout'] = $this->timeout;
        }
        if ($this->connectTimeout !== null) {
            $guzzleConfig['connect_timeout'] = $this->connectTimeout;
        }

        $this->client = new GuzzleClient($guzzleConfig);
    }

    private function validateTimeout(mixed $value, string $name): int|float
    {
        if ((!is_int($value) && !is_float($value)) || $value < 0) {
            throw new InvalidArgumentException(sprintf('%s must be a non-negative number of seconds', $name));
        }

        return $value;
    }

    private function createDefaultDecider(int $maxRetries = 3): Closure
    {
        return function ($retries, RequestInterface $request, ?ResponseInterface $response = null, $error = null) use ($maxRetries): bool {
            if ($retries >= $maxRetries) {
                return false;
            }
            if ($response && $response->getStatusCode() > 499) {
                return true;
            }
            return (bool) $error;
        };
    }

    private function createExponentialDelay(): Closure
    {
        return fn($retries): int => (int) 2 ** ($retries - 1) * 1000;
    }

    /**
     * @return array{
     *     id: int,
     *     description: string,
     *     created: string|null,
     *     lastUsed: string|null,
     *     expires: string|null,
     *     isSessionToken: bool,
     *     isExpired: bool,
     *     isDisabled: bool,
     *     scopes: list<string>,
     *     type: string,
     *     creator: array{
     *         id: int|string,
     *         name: string
     *     },
     *     user?: array{
     *         id: int,
     *         name: string,
     *         email: string,
     *         mfaEnabled: bool,
     *         features: list<string>,
     *         canAccessLogs: bool,
     *         isSuperAdmin: bool
     *     }
     * }
     */
    public function verifyToken(): array
    {
        return $this->apiGet('/manage/tokens/verify');
    }

    /**
     * @return array<string, mixed>
     */
    public function createSessionToken(): array
    {
        return $this->apiPost('/manage/current-user/session-token');
    }

    /**
     * Resolves a programmatic Connection bearer token (kbc_at_* / kbc_pat_*) into a legacy
     * Storage token for the given project, via Connection's internal auth-bridge resolver.
     *
     * The calling service authenticates itself through this client's configured authentication
     * strategy (Kubernetes service account JWT via `kubernetesTokenPath`/`jwtToken`, or a super
     * Manage API token with the `internal:auth-bridge:resolve-storage-token` scope). The user's
     * token to resolve is passed separately in the X-Subject-Token header.
     *
     * @param int $projectId Project whose Storage token should be resolved (must be > 0).
     * @param string $subjectToken Bare programmatic token, without the "Bearer " scheme.
     * @return array{
     *     storageToken: string,
     *     projectId: int,
     *     tokenId: string,
     *     userId: string,
     *     expiresAt: string|null,
     *     tokenDetail: array<string, mixed>
     * } `tokenDetail` carries the same payload as GET /v2/storage/tokens/verify,
     *   so no follow-up verify call is needed.
     */
    public function resolveStorageToken(int $projectId, #[SensitiveParameter] string $subjectToken): array
    {
        return $this->request('POST', '/manage/internal/auth-bridge/resolve-storage-token', [
            'headers' => [
                'X-Subject-Token' => 'Bearer ' . $subjectToken,
            ],
            'json' => [
                'projectId' => $projectId,
            ],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMaintainers(): array
    {
        return $this->apiGet('/manage/maintainers');
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createMaintainer(array $params): array
    {
        return $this->apiPost('/manage/maintainers', $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function updateMaintainer(int $maintainerId, array $params = []): array
    {
        return $this->apiPatch($this->encode('/manage/maintainers/%s', $maintainerId), $params);
    }

    public function deleteMaintainer(int $maintainerId): void
    {
        $this->apiDelete($this->encode('/manage/maintainers/%s', $maintainerId));
    }

    /**
     * @return array<string, mixed>
     */
    public function getMaintainer(int $maintainerId): array
    {
        return $this->apiGet($this->encode('/manage/maintainers/%s', $maintainerId));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMaintainerMembers(int $maintainerId): array
    {
        return $this->apiGet($this->encode('/manage/maintainers/%s/users', $maintainerId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function addUserToMaintainer(int $maintainerId, array $params = []): array
    {
        return $this->apiPost($this->encode('/manage/maintainers/%s/users', $maintainerId), $params);
    }

    public function removeUserFromMaintainer(int $maintainerId, int|string $userEmailOrId): void
    {
        $this->apiDelete($this->encode('/manage/maintainers/%s/users/%s', $maintainerId, $userEmailOrId));
    }

    public function removeUser(int|string $idOrEmail): void
    {
        $this->apiDelete($this->encode('/manage/users/%s', $idOrEmail));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function inviteUserToMaintainer(int $maintainerId, array $params = []): array
    {
        return $this->apiPost($this->encode('manage/maintainers/%s/invitations', $maintainerId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function listMaintainerInvitations(int $id): array
    {
        return $this->apiGet($this->encode('/manage/maintainers/%s/invitations', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function getMaintainerInvitation(int $maintainerId, int $invitationId): array
    {
        return $this->apiGet($this->encode('/manage/maintainers/%s/invitations/%s', $maintainerId, $invitationId));
    }

    public function cancelMaintainerInvitation(int $maintainerId, int $invitationId): void
    {
        $this->apiDelete($this->encode('/manage/maintainers/%s/invitations/%s', $maintainerId, $invitationId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listMyMaintainerInvitations(): array
    {
        return $this->apiGet('/manage/current-user/maintainers-invitations');
    }

    public function acceptMyMaintainerInvitation(int $id): void
    {
        $this->apiPut($this->encode('/manage/current-user/maintainers-invitations/%s', $id), []);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMyMaintainerInvitation(int $id): array
    {
        return $this->apiGet($this->encode('/manage/current-user/maintainers-invitations/%s', $id));
    }

    public function declineMyMaintainerInvitation(int $id): void
    {
        $this->apiDelete($this->encode('/manage/current-user/maintainers-invitations/%s', $id));
    }

    public function joinMaintainer(int $maintainerId): void
    {
        $this->apiPost($this->encode('/manage/maintainers/%s/join-maintainer', $maintainerId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listMaintainerOrganizations(int|string $maintainerId): array
    {
        return $this->apiGet($this->encode('/manage/maintainers/%s/organizations', $maintainerId));
    }

    /**
     * @param list<array{key: string, value: string}> $metadata
     * @return array<mixed>
     */
    public function setMaintainerMetadata(int $maintainerId, string $provider, array $metadata): array
    {
        return $this->apiPost($this->encode('/manage/maintainers/%s/metadata', $maintainerId), [
            'provider' => $provider,
            'metadata' => $metadata,
        ]);
    }

    /**
     * @return array<mixed>
     */
    public function listMaintainerMetadata(int $maintainerId): array
    {
        return $this->apiGet($this->encode('/manage/maintainers/%s/metadata', $maintainerId));
    }

    public function deleteMaintainerMetadata(int $maintainerId, int $metadataId): void
    {
        $this->apiDelete($this->encode('/manage/maintainers/%s/metadata/%s', $maintainerId, $metadataId));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listOrganizations(): array
    {
        return $this->apiGet('/manage/organizations');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listOrganizationProjects(int $organizationId): array
    {
        return $this->apiGet($this->encode('/manage/organizations/%s/projects', $organizationId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createOrganization(int $maintainerId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/maintainers/%s/organizations', $maintainerId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrganization(int $organizationId): array
    {
        return $this->apiGet($this->encode('/manage/organizations/%s', $organizationId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function updateOrganization(int $organizationId, array $params): array
    {
        return $this->apiPatch($this->encode('/manage/organizations/%s', $organizationId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function enableOrganizationMfa(int $organizationId): array
    {
        return $this->apiPatch($this->encode('/manage/organizations/%s/force-mfa', $organizationId), []);
    }

    /**
     * @return array<string, mixed>
     */
    public function listOrganizationUsers(int $organizationId): array
    {
        return $this->apiGet($this->encode('manage/organizations/%s/users', $organizationId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listOrganizationProjectsUsers(int $organizationId): array
    {
        return $this->apiGet($this->encode('manage/organizations/%s/projects-users', $organizationId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function addUserToOrganization(int $organizationId, array $params = []): array
    {
        return $this->apiPost($this->encode('manage/organizations/%s/users', $organizationId), $params);
    }

    public function removeUserFromOrganization(int $organizationId, int|string $userEmailOrId): void
    {
        $this->apiDelete($this->encode('manage/organizations/%s/users/%s', $organizationId, $userEmailOrId));
    }

    public function deleteOrganization(int $id): void
    {
        $this->apiDelete($this->encode('/manage/organizations/%s', $id));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function inviteUserToOrganization(int $organizationId, array $params = []): array
    {
        return $this->apiPost($this->encode('manage/organizations/%s/invitations', $organizationId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function listOrganizationInvitations(int $id): array
    {
        return $this->apiGet($this->encode('/manage/organizations/%s/invitations', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrganizationInvitation(int $organizationId, int $invitationId): array
    {
        return $this->apiGet($this->encode('/manage/organizations/%s/invitations/%s', $organizationId, $invitationId));
    }

    public function cancelOrganizationInvitation(int $organizationId, int $invitationId): void
    {
        $this->apiDelete($this->encode('/manage/organizations/%s/invitations/%s', $organizationId, $invitationId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listMyOrganizationInvitations(): array
    {
        return $this->apiGet('/manage/current-user/organizations-invitations');
    }

    public function acceptMyOrganizationInvitation(int $id): void
    {
        $this->apiPut($this->encode('/manage/current-user/organizations-invitations/%s', $id), []);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMyOrganizationInvitation(int $id): array
    {
        return $this->apiGet($this->encode('/manage/current-user/organizations-invitations/%s', $id));
    }

    public function declineMyOrganizationInvitation(int $id): void
    {
        $this->apiDelete($this->encode('/manage/current-user/organizations-invitations/%s', $id));
    }

    public function joinOrganization(int $organizationId): void
    {
        $this->apiPost($this->encode('/manage/organizations/%s/join-organization', $organizationId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createProject(int $organizationId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/organizations/%s/projects', $organizationId), $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function updateProject(int $id, array $params): array
    {
        return $this->apiPut($this->encode('/manage/projects/%s', $id), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function getProject(int $id): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s', $id));
    }

    /**
     * @return list<array{
     *     id: int,
     *     name: string,
     *     email: string,
     * }>
     */
    public function listProjectReviewers(int $projectId): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/reviewers', $projectId));
    }

    /**
     * @param list<int> $adminIds
     */
    public function updateProjectReviewers(int $projectId, array $adminIds): void
    {
        $this->apiPut($this->encode('/manage/projects/%s/reviewers', $projectId), [
            'adminIds' => $adminIds,
        ]);
    }

    public function deleteProject(int $id): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s', $id));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function undeleteProject(int $id, array $params = []): void
    {
        $this->apiDelete($this->encode('/manage/deleted-projects/%s?', $id) . http_build_query($params));
    }

    /**
     * Returns the cursor-paginated collection `{data, meta: {total, limit, cursor}, links: {self, first, next}}` as sent on the wire.
     *
     * - filters go in `$params['filter']`, e.g. `['status' => 'purged', 'organizationId' => 1]` (wire form `filter[status]`)
     * - pagination goes in `$params['page']` as `['after' => string, 'limit' => int]` (wire form `page[after]`, `page[limit]`);
     *   `after` is the cursor from `links.next` or built as `meta.cursor` describes; nothing is added, so the server
     *   defaults apply (first page, limit 20)
     * - a bool `filter.overdue` is sent as `1`/`0`, which the API accepts
     *
     * @param array<string, mixed> $params
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{
     *         total: int,
     *         limit: int,
     *         cursor: array{param: string, encoding: string, fields: list<array{name: string, type: string, nullable: bool}>, order: string},
     *     },
     *     links: array{self: string, first: string, next: string|null},
     * }
     */
    public function listDeletedProjects(array $params = []): array
    {
        return $this->apiGet('/manage/deleted-projects?' . http_build_query($params));
    }

    /**
     * Searches projects, organizations, maintainers and users; returns one cursor-paginated collection per type the
     * caller may read, keyed by type (`project`, `organization`, `maintainer`, `user`).
     *
     * - `$params['q']` is the search term
     * - `$params['filter']['types']` is a comma-separated subset of the types
     * - `$params['page']` is `['after' => string, 'limit' => int]`; `after` needs exactly one type in the filter
     *
     * @param array<string, mixed> $params
     * @return array<string, array{
     *     data: list<array<string, mixed>>,
     *     meta: array{
     *         total: int,
     *         limit: int,
     *         cursor: array{param: string, encoding: string, fields: list<array{name: string, type: string, nullable: bool}>, order: string},
     *     },
     *     links: array{self: string, first: string, next: string|null},
     * }>
     */
    public function search(array $params): array
    {
        return $this->apiGet('/manage/search?' . http_build_query($params));
    }

    /**
     * @return array{deleted: int, purged: int, overdue: int}
     */
    public function getDeletedProjectsStats(): array
    {
        return $this->apiGet('/manage/deleted-projects/stats');
    }

    /**
     * @return array<string, mixed>
     */
    public function getDeletedProject(int $id): array
    {
        return $this->apiGet($this->encode('/manage/deleted-projects/%s', $id));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function purgeDeletedProject(int $id, array $params = []): array
    {
        return $this->apiPost($this->encode('/manage/deleted-projects/%s/purge', $id), $params);
    }

    /**
     * @return list<array{
     *     id: int,
     *     name: string,
     *     email: string,
     *     mfaEnabled: bool,
     *     features: list<string>,
     *     canAccessLogs: bool,
     *     isSuperAdmin: bool,
     *     expires: ?string,
     *     created: ?string,
     *     reason: ?string,
     *     role: string,
     *     status: string,
     *     invitor: ?array{id: int, name: string, email: string},
     *     approver: ?array{id: int, name: string, email: string},
     *     canApproveMergeRequests: bool,
     *     isOrganizationMember: bool,
     *     customRoles?: list<array{id: string, name: string}>,
     * }>
     */
    public function listProjectUsers(int $id): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/users', $id));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listProjectInvitations(int $id): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/invitations', $id));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMyProjectInvitations(): array
    {
        return $this->apiGet('/manage/current-user/projects-invitations');
    }

    public function acceptMyProjectInvitation(int $id): void
    {
        $this->apiPut($this->encode('/manage/current-user/projects-invitations/%s', $id), []);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMyProjectInvitation(int $id): array
    {
        return $this->apiGet($this->encode('/manage/current-user/projects-invitations/%s', $id));
    }

    public function declineMyProjectInvitation(int $id): void
    {
        $this->apiDelete($this->encode('/manage/current-user/projects-invitations/%s', $id));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function addUserToProject(int $projectId, array $params = []): void
    {
        $this->apiPost($this->encode('/manage/projects/%s/users', $projectId), $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function inviteUserToProject(int $projectId, array $params = []): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/invitations', $projectId), $params);
    }

    public function removeUserFromProject(int $projectId, int|string $userEmailOrId): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/users/%s', $projectId, $userEmailOrId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function updateUserProjectMembership(int $projectId, int $userId, array $params): array
    {
        return $this->apiPatch($this->encode('/manage/projects/%s/users/%s', $projectId, $userId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function getProjectInvitation(int $projectId, int $invitationId): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/invitations/%s', $projectId, $invitationId));
    }

    public function cancelProjectInvitation(int $projectId, int $invitationId): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/invitations/%s', $projectId, $invitationId));
    }

    public function enableProject(int $projectId): void
    {
        $this->apiPost($this->encode('/manage/projects/%s/disabled', $projectId), [
           'isDisabled' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function disableProject(int $projectId, array $params = []): void
    {
        $this->apiPost($this->encode('/manage/projects/%s/disabled', $projectId), array_merge($params, [
            'isDisabled' => true,
        ]));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createProjectStorageToken(int $projectId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/tokens', $projectId), $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function giveProjectCredits(int $projectId, array $params = []): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/credits', $projectId), $params);
    }

    /**
     * Triggers an automatic pay-as-you-go top-up for the given project.
     *
     * Requires a super Manage API token holding the `payg:top-up:try` scope.
     *
     * @return array<array-key, mixed>
     * @throws PayAsYouGoTopUpLockedException When a top-up for the project is already in progress
     *     (HTTP 429, string code `topUp.alreadyInProgress`).
     * @throws ClientException On any other Manage API error.
     */
    public function payAsYouGoTopUpTry(int $projectId): array
    {
        try {
            return (array) $this->apiPost('/pay-as-you-go/top-up/try', [
                'idProject' => $projectId,
            ]);
        } catch (ClientException $e) {
            // The endpoint returns HTTP 429 + "topUp.alreadyInProgress" when a top-up for the project
            // is already running; surface it as a dedicated, separately catchable exception.
            if ($e->getCode() === 429 && $e->getStringCode() === 'topUp.alreadyInProgress') {
                throw new PayAsYouGoTopUpLockedException(
                    $e->getMessage(),
                    $e->getCode(),
                    $e,
                    $e->getStringCode(),
                    $e->getContextParams(),
                );
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function assignProjectStorageBackend(int $projectId, ?int $backendId): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/storage-backend', $projectId), [
            'storageBackendId' => (int) $backendId,
        ]);
    }

    public function removeProjectStorageBackend(int $projectId, int $backendId): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/storage-backend/%s', $projectId, $backendId));
    }

    /**
     * @return array<string, mixed>
     */
    public function assignFileStorage(int $projectId, ?int $storageId): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/file-storage', $projectId), [
           'fileStorageId' => (int) $storageId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function changeProjectOrganization(int $projectId, int $newOrganizationId): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/organizations', $projectId), [
            'organizationId' => $newOrganizationId,
        ]);
    }

    /**
     * @param list<array{name: string, value: mixed}> $limits
     * @return array<string, mixed>
     */
    public function setProjectLimits(int $projectId, array $limits): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/limits', $projectId), [
           'limits' => $limits,
        ]);
    }

    public function removeProjectLimit(int $projectId, string $limitName): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/limits/%s', $projectId, $limitName));
    }

    /**
     * @param list<array{key: string, value: string}> $metadata
     * @return array<mixed>
     */
    public function setProjectMetadata(int $projectId, string $provider, array $metadata): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/metadata', $projectId), [
            'provider' => $provider,
            'metadata' => $metadata,
        ]);
    }

    /**
     * @return array<mixed>
     */
    public function listProjectMetadata(int $projectId): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/metadata', $projectId));
    }

    public function deleteProjectMetadata(int $projectId, int $metadataId): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/metadata/%s', $projectId, $metadataId));
    }

    /**
     * @param list<array{key: string, value: string}> $metadata
     * @return array<mixed>
     */
    public function setOrganizationMetadata(int $organizationId, string $provider, array $metadata): array
    {
        return $this->apiPost($this->encode('/manage/organizations/%s/metadata', $organizationId), [
            'provider' => $provider,
            'metadata' => $metadata,
        ]);
    }

    /**
     * @return array<mixed>
     */
    public function listOrganizationMetadata(int $organizationId): array
    {
        return $this->apiGet($this->encode('/manage/organizations/%s/metadata', $organizationId));
    }

    public function deleteOrganizationMetadata(int $organizationId, int $metadataId): void
    {
        $this->apiDelete($this->encode('/manage/organizations/%s/metadata/%s', $organizationId, $metadataId));
    }

    /**
     * @param array<string, mixed> $params the role definition: name, description, scope, organizationId, optional projectId, grants
     * @return array<string, mixed>
     */
    public function createRole(array $params): array
    {
        return $this->apiPost('/manage/roles', $params);
    }

    /**
     * @param array<string, mixed> $params organizationId, optional q, limit, offset
     * @return list<array<string, mixed>>
     */
    public function listRoles(array $params): array
    {
        return $this->apiGet('/manage/roles?' . http_build_query($params));
    }

    /**
     * @return array<string, mixed>
     */
    public function getRole(string $roleId): array
    {
        return $this->apiGet($this->encode('/manage/roles/%s', $roleId));
    }

    /**
     * @param array<string, mixed> $params the read version, optional grants and description
     * @return array<string, mixed>
     */
    public function updateRole(string $roleId, array $params): array
    {
        return $this->apiPatch($this->encode('/manage/roles/%s', $roleId), $params);
    }

    public function deleteRole(string $roleId): void
    {
        $this->apiDelete($this->encode('/manage/roles/%s', $roleId));
    }

    /**
     * @return array<string, mixed>
     */
    public function assignRole(string $roleId, int $adminId, int $projectId): array
    {
        return $this->apiPost($this->encode('/manage/roles/%s/assignments', $roleId), [
            'adminId' => $adminId,
            'projectId' => $projectId,
        ]);
    }

    public function unassignRole(string $roleId, int $adminId, int $projectId): void
    {
        $this->apiDelete(
            $this->encode('/manage/roles/%s/assignments/%s', $roleId, $adminId)
            . '?' . http_build_query(['projectId' => $projectId]),
        );
    }

    /**
     * @param array{email: string, roleIds: list<string>, expirationSeconds?: int, reason?: string} $params
     * @return array<string, mixed>
     */
    public function addCustomOnlyMember(int $projectId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/custom-only-members', $projectId), $params);
    }

    /**
     * @param array{email: string, roleIds: list<string>, expirationSeconds?: int, reason?: string} $params
     * @return array<string, mixed>
     */
    public function createCustomOnlyInvitation(int $projectId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/custom-only-invitations', $projectId), $params);
    }

    /**
     * @param array{name: string, description?: string} $params
     * @return array<string, mixed>
     */
    public function createServiceAccount(int $organizationId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/organizations/%s/service-accounts', $organizationId), $params);
    }

    /**
     * One cursor-paginated page of the organization's service accounts.
     *
     * - `$params['page']` is `['after' => string, 'limit' => int]`; `after` is the cursor from `links.next` or built
     *   as `meta.cursor` describes; omitted, the server defaults apply (first page, limit 20)
     *
     * @param array<string, mixed> $params
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{
     *         total: int,
     *         limit: int,
     *         cursor: array{param: string, encoding: string, fields: list<array{name: string, type: string, nullable: bool}>, order: string},
     *     },
     *     links: array{self: string, first: string, next: string|null},
     * }
     */
    public function listServiceAccounts(int $organizationId, array $params = []): array
    {
        $path = $this->encode('/manage/organizations/%s/service-accounts', $organizationId);

        return $this->apiGet($params === [] ? $path : $path . '?' . http_build_query($params));
    }

    /**
     * @return array<string, mixed>
     */
    public function getServiceAccount(int $organizationId, int $serviceAccountId): array
    {
        return $this->apiGet(
            $this->encode('/manage/organizations/%s/service-accounts/%s', $organizationId, $serviceAccountId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function disableServiceAccount(int $organizationId, int $serviceAccountId): array
    {
        return $this->apiPost(
            $this->encode('/manage/organizations/%s/service-accounts/%s/disable', $organizationId, $serviceAccountId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function addServiceAccountToProject(int $projectId, int $serviceAccountId): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/service-accounts', $projectId), [
            'serviceAccountId' => $serviceAccountId,
        ]);
    }

    public function removeServiceAccountFromProject(int $projectId, int $serviceAccountId): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/service-accounts/%s', $projectId, $serviceAccountId));
    }

    /**
     * @param array{serviceAccountId: int, componentId: string, configurationId: string, holderService: string} $params
     * @return array<string, mixed>
     */
    public function createAuthorityRecord(int $projectId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/authority-records', $projectId), $params);
    }

    /**
     * One cursor-paginated page of the project's authority records, revoked ones included.
     *
     * - `$params['page']` is `['after' => string, 'limit' => int]`; `after` is the cursor from `links.next`;
     *   omitted, the server defaults apply (first page, limit 20)
     *
     * @param array<string, mixed> $params
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{
     *         total: int,
     *         limit: int,
     *         cursor: array{param: string, encoding: string, fields: list<array{name: string, type: string, nullable: bool}>, order: string},
     *     },
     *     links: array{self: string, first: string, next: string|null},
     * }
     */
    public function listAuthorityRecords(int $projectId, array $params = []): array
    {
        $path = $this->encode('/manage/projects/%s/authority-records', $projectId);

        return $this->apiGet($params === [] ? $path : $path . '?' . http_build_query($params));
    }

    /**
     * The record with its live minted tokens (`mintedTokens`: id, created, expires; never a secret).
     *
     * @return array<string, mixed>
     */
    public function getAuthorityRecord(int $projectId, int $recordId): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/authority-records/%s', $projectId, $recordId));
    }

    /**
     * @return array<string, mixed>
     */
    public function revokeAuthorityRecord(int $projectId, int $recordId): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/authority-records/%s/revoke', $projectId, $recordId));
    }

    /**
     * @param array{projectId?: int, limit?: int, offset?: int} $params
     * @return list<array<string, mixed>>
     */
    public function listRoleAssignments(string $roleId, array $params = []): array
    {
        $url = $this->encode('/manage/roles/%s/assignments', $roleId);
        if ($params !== []) {
            $url .= '?' . http_build_query($params);
        }

        return $this->apiGet($url);
    }

    /**
     * @return array<string, mixed>
     */
    public function createFeature(
        string $name,
        string $type,
        string $title,
        string $description,
        ?bool $canBeManageByAdmin = false,
        ?bool $canBeManagedViaAPI = true,
        ?bool $canBeManagedByOrganizationAdmin = null,
    ): array {
        $data = [
            'name' => $name,
            'type' => $type,
            'title' => $title,
            'description' => $description,
            'canBeManageByAdmin' => $canBeManageByAdmin,
            'canBeManagedViaAPI' => $canBeManagedViaAPI,
        ];
        if ($canBeManagedByOrganizationAdmin !== null) {
            $data['canBeManagedByOrganizationAdmin'] = $canBeManagedByOrganizationAdmin;
        }

        return $this->apiPost('/manage/features', $data);
    }

    /**
     * @param array<string, mixed>|null $options
     * @return array<string, mixed>
     */
    public function updateFeature(int $id, ?array $options = []): array
    {
        return $this->apiPatch($this->encode('/manage/features/%s', $id), $options ?? []);
    }

    public function removeFeature(int|string $id): void
    {
        $this->apiDelete($this->encode('/manage/features/%s', $id));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function listFeatures(array $params = []): array
    {
        $url = '/manage/features';
        if (isset($params['type'])) {
            $url .= '?' . http_build_query(['type' => $params['type']]);
        }
        return $this->apiGet($url);
    }

    /**
     * @return array<string, mixed>
     */
    public function getFeature(int $id): array
    {
        return $this->apiGet($this->encode('/manage/features/%s', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function getFeatureProjects(int $id): array
    {
        return $this->apiGet($this->encode('/manage/features/%s/projects', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function getFeatureAdmins(int $id): array
    {
        return $this->apiGet($this->encode('/manage/features/%s/admins', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function addProjectFeature(int $projectId, ?string $feature): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/features', $projectId), [
           'feature' => (string) $feature,
        ]);
    }

    public function removeProjectFeature(int $projectId, string $feature): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/features/%s', $projectId, $feature));
    }

    /**
     * @return array<string, mixed>
     */
    public function getUser(int|string $emailOrId): array
    {
        return $this->apiGet($this->encode('/manage/users/%s', $emailOrId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function updateUser(int|string $emailOrId, array $params): array
    {
        return $this->apiPut($this->encode('/manage/users/%s', $emailOrId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function addUserFeature(int|string $emailOrId, string $feature): array
    {
        return $this->apiPost($this->encode('/manage/users/%s/features', $emailOrId), [
            'feature' => $feature,
        ]);
    }

    public function removeUserFeature(int|string $emailOrId, string $feature): void
    {
        $this->apiDelete($this->encode('/manage/users/%s/features/%s', $emailOrId, $feature));
    }

    /**
     * @param list<array{key: string, value: string}> $metadata
     * @return array<string, mixed>
     */
    public function setUserMetadata(int|string $emailOrId, string $provider, array $metadata): array
    {
        return $this->apiPost($this->encode('/manage/users/%s/metadata', $emailOrId), [
            'provider' => $provider,
            'metadata' => $metadata,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function listUserMetadata(int|string $emailOrId): array
    {
        return $this->apiGet($this->encode('/manage/users/%s/metadata', $emailOrId));
    }

    public function deleteUserMetadata(int|string $emailOrId, int $metadataId): void
    {
        $this->apiDelete($this->encode('/manage/users/%s/metadata/%s', $emailOrId, $metadataId));
    }

    /**
     * @return array<string, mixed>
     */
    public function getProjectTemplate(string $templateStringId): array
    {
        return $this->apiGet($this->encode('/manage/project-templates/%s', $templateStringId));
    }

    /**
     * @return array<string, mixed>
     */
    public function getProjectTemplates(): array
    {
        return $this->apiGet('/manage/project-templates');
    }

    /**
     * @return array<string, mixed>
     */
    public function getProjectTemplateFeatures(string $templateStringId): array
    {
        return $this->apiGet($this->encode('/manage/project-templates/%s/features', $templateStringId));
    }

    public function disableUserMFA(int|string $emailOrId): void
    {
        $this->apiDelete($this->encode('/manage/users/%s/mfa', $emailOrId));
    }

    /**
     * @param array{q?: string, limit?: int, offset?: int} $params
     * @return list<array<string, mixed>>
     */
    public function listUsers(array $params = []): array
    {
        $url = '/manage/users';
        if ($params !== []) {
            $url .= '?' . http_build_query($params);
        }
        return $this->apiGet($url);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listUserOrganizations(int $userId): array
    {
        return $this->apiGet($this->encode('/manage/users/%s/organizations', $userId));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listUserProjects(int $userId): array
    {
        return $this->apiGet($this->encode('/manage/users/%s/projects', $userId));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listUserMaintainers(int $userId): array
    {
        return $this->apiGet($this->encode('/manage/users/%s/maintainers', $userId));
    }

    /**
     * @return array<string, mixed>
     */
    public function grantUserSuperAdmin(int $userId): array
    {
        return $this->apiPost($this->encode('/manage/users/%s/super-admin', $userId));
    }

    /**
     * DELETE .../super-admin returns the updated user, unlike most other
     * DELETE endpoints — goes through request() directly since apiDelete()
     * discards the response body.
     *
     * @return array<string, mixed>
     */
    public function removeUserSuperAdmin(int|string $emailOrId): array
    {
        return $this->request('DELETE', $this->encode('/manage/users/%s/super-admin', $emailOrId));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createS3FileStorage(array $options): array
    {
        return $this->apiPost('manage/file-storage-s3', $options);
    }

    /**
     * @return array<string, mixed>
     */
    public function setS3FileStorageAsDefault(int $fileStorageId): array
    {
        return $this->apiPost($this->encode('/manage/file-storage-s3/%s/default', $fileStorageId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listS3FileStorage(): array
    {
        return $this->apiGet('manage/file-storage-s3');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function rotateS3FileStorageCredentials(int $fileStorageId, array $options): array
    {
        return $this->apiPost($this->encode('manage/file-storage-s3/%s/credentials', $fileStorageId), $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createAbsFileStorage(array $options): array
    {
        return $this->apiPost('manage/file-storage-abs', $options);
    }

    /**
     * @return array<string, mixed>
     */
    public function setAbsFileStorageAsDefault(int $fileStorageId): array
    {
        return $this->apiPost($this->encode('/manage/file-storage-abs/%s/default', $fileStorageId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listAbsFileStorage(): array
    {
        return $this->apiGet('manage/file-storage-abs/');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function rotateAbsFileStorageCredentials(int $fileStorageId, array $options): array
    {
        return $this->apiPost($this->encode('manage/file-storage-abs/%s/credentials', $fileStorageId), $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function updateStorageBackend(int $storageBackendId, array $options): array
    {
        return $this->apiPatch($this->encode('/manage/storage-backend/%s', $storageBackendId), $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createStorageBackendBigquery(array $options): array
    {
        return $this->apiPost('/manage/storage-backend/bigquery', $options);
    }

    /**
     * Register a DuckLake backend: a PostgreSQL catalog plus the object-storage bucket the
     * sessions address. On a GCP stack this also mints the HMAC key the driver signs with.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createStorageBackendDuckLake(array $options): array
    {
        return $this->apiPost('/manage/storage-backend/ducklake', $options);
    }

    /**
     * Server-side BigQuery backend creation: connection mints the first key on an
     * already-provisioned master service account. The backend is created not-yet-active; call
     * activateStorageBackend() afterwards to smoke-test and enable it.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createStorageBackendBigqueryServerSide(array $options): array
    {
        return $this->apiPost('/manage/storage-backend/bigquery/server-side', $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function updateStorageBackendBigquery(int $storageBackendId, array $options): array
    {
        return $this->apiPatch($this->encode('/manage/storage-backend/%s/bigquery', $storageBackendId), $options);
    }

    public function removeStorageBackend(int $storageBackendId): void
    {
        $this->apiDelete($this->encode('/manage/storage-backend/%s', $storageBackendId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listStorageBackend(): array
    {
        return $this->apiGet('manage/storage-backend');
    }

    /**
     * @return array<mixed>
     */
    public function getStorageBackend(int $id): array
    {
        return $this->apiGet(sprintf('manage/storage-backend/%s', $id));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getStorageBackendProjects(int $id, array $params = []): array
    {
        $defaultParams = [
            'limit' => 100,
            'offset' => 0,
        ];

        $queryParams = array_merge($defaultParams, $params);
        return $this->apiGet($this->encode('/manage/storage-backend/%s/projects?', $id) . http_build_query($queryParams));
    }

    /**
     * @return array<string, mixed>
     */
    public function getStorageBackendMaintainers(int $id): array
    {
        return $this->apiGet($this->encode('/manage/storage-backend/%s/maintainers', $id));
    }

    /**
     * @return array{taxonomy: string, syncedAt: string|null, syncedByProject: array{id: int, name: string|null}|null, policyTags: list<array{name: string, displayName: string, description: string, parent: ?string}>}
     */
    public function getStorageBackendPolicyTagCatalog(int $id): array
    {
        return $this->apiGet($this->encode('/manage/storage-backend/%s/policy-tags/catalog', $id));
    }

    /**
     * @param int|null $projectId read the taxonomy as this project only; null lets Keboola choose
     * @return array{taxonomy: string, syncedAt: string|null, syncedByProject: array{id: int, name: string|null}|null, policyTags: list<array{name: string, displayName: string, description: string, parent: ?string}>}
     */
    public function refreshStorageBackendPolicyTagCatalog(int $id, ?int $projectId = null): array
    {
        return $this->apiPost(
            $this->encode('/manage/storage-backend/%s/policy-tags/refresh-catalog', $id),
            $projectId === null ? [] : ['projectId' => $projectId],
        );
    }

    /**
     * @param array<string, mixed> $params format, roleProject, roleName, createTaxonomy, resourceScopes, probeTags
     * @return array{format: string, content: string}
     */
    public function getStorageBackendPolicyTagEnablementGuide(int $id, array $params): array
    {
        return $this->apiGet(
            $this->encode('/manage/storage-backend/%s/policy-tags/enablement-guide?', $id) . http_build_query($params),
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createSnowflakeStorageBackend(array $options): array
    {
        return $this->apiPost('/manage/storage-backend/snowflake', $options);
    }

    /**
     * @return array<string, mixed>
     */
    public function activateStorageBackend(int $backendId): array
    {
        return $this->apiPost($this->encode('/manage/storage-backend/%s/activate', $backendId), []);
    }

    /**
     * @return list<array{
     *     id: int,
     *     description: string,
     *     created: string|null,
     *     lastUsed: string|null,
     *     expires: string|null,
     *     isDisabled: bool,
     *     isExpired: bool,
     *     scopes: list<string>,
     *     creator: array{id: int|null, name: string|null}
     * }>
     */
    public function listApplicationTokens(): array
    {
        return $this->apiGet('manage/application-tokens');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createApplicationToken(array $options): array
    {
        return $this->apiPost('manage/application-tokens', $options);
    }

    public function deleteApplicationToken(int $id): void
    {
        $this->apiDelete($this->encode('manage/application-tokens/%s', (string) $id));
    }

    /**
     * The scopes this stack defines.
     *
     * - Not an enum the API enforces: a token may carry any string.
     * - Meant for offering the known ones, so an unlisted scope is still accepted on create.
     *
     * @return list<string>
     */
    public function listApplicationTokenScopes(): array
    {
        return $this->apiGet('manage/application-tokens/scopes');
    }

    /**
     * @param bool $includeInactive Also return applications that have no active version.
     *                              Requires super-admin rights; the plain list is public.
     * @return list<array{
     *     stringId: string,
     *     name: string,
     *     version: string|null,
     *     basePath: string|null,
     *     type: string|null,
     *     scripts: list<string>,
     *     styles: list<string>,
     *     preloads: list<string>,
     *     isCritical: bool,
     *     commitSha: string|null
     * }>
     */
    public function listUiApps(bool $includeInactive = false): array
    {
        return $this->apiGet($includeInactive ? 'manage/ui-apps?includeInactive=true' : 'manage/ui-apps');
    }

    /**
     * @return array{
     *     id: int,
     *     stringId: string,
     *     name: string,
     *     created: string,
     *     versions: list<array{
     *         id: int,
     *         version: string,
     *         created: string,
     *         isActive: bool,
     *         isCritical: bool,
     *         buildUrl: string|null,
     *         commitSha: string|null
     *     }>
     * }
     */
    public function getUiApp(string $id): array
    {
        return $this->apiGet($this->encode('manage/ui-apps/%s', $id));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function registerUiApp(array $options): array
    {
        return $this->apiPost('manage/ui-apps', $options);
    }

    public function renameUiApp(string $id, string $name): void
    {
        $this->apiPatch($this->encode('manage/ui-apps/%s', $id), ['name' => $name]);
    }

    public function deleteUiApp(string $name): void
    {
        $this->apiDelete($this->encode('manage/ui-apps/%s', $name));
    }

    public function activateUiAppVersion(string $id, string $version): void
    {
        $this->apiPost($this->encode('manage/ui-apps/%s/activate/%s', $id, $version));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runCommand(array $options): array
    {
        return $this->apiPost('/manage/commands', $options);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMyProjectJoinRequests(): array
    {
        return $this->apiGet('/manage/current-user/projects-join-requests');
    }

    /**
     * @return array<string, mixed>
     */
    public function getMyProjectJoinRequest(int $id): array
    {
        return $this->apiGet($this->encode('/manage/current-user/projects-join-requests/%s', $id));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function requestAccessToProject(int $projectId, array $params = []): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/request-access', $projectId), $params);
    }

    public function joinProject(int $projectId): void
    {
        $this->apiPost($this->encode('/manage/projects/%s/join-project', $projectId));
    }

    public function deleteMyProjectJoinRequest(int $id): void
    {
        $this->apiDelete($this->encode('/manage/current-user/projects-join-requests/%s', $id));
    }

    public function approveMyProjectJoinRequest(int $id): void
    {
        $this->apiPut($this->encode('/manage/current-user/projects-join-requests/%s', $id), []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listProjectJoinRequests(int $id): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/join-requests', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function getProjectJoinRequest(int $projectId, int $joinRequestId): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/join-requests/%s', $projectId, $joinRequestId));
    }

    public function approveProjectJoinRequest(int $projectId, int $joinRequestId): void
    {
        $this->apiPut($this->encode('/manage/projects/%s/join-requests/%s', $projectId, $joinRequestId), []);
    }

    public function rejectProjectJoinRequest(int $projectId, int $joinRequestId): void
    {
        $this->apiDelete($this->encode('/manage/projects/%s/join-requests/%s', $projectId, $joinRequestId));
    }

    /**
     * Encode url parameters with `urlencode`. Use `printf` syntax for variables in url (%s, %d, ...).
     *
     * @param int|string ...$params
     */
    private function encode(string $url, int|string ...$params): string
    {
        foreach ($params as &$param) {
            $param = rawurlencode((string) $param);
        }
        return vsprintf($url, $params);
    }

    private function apiGet(string $url): mixed
    {
        return $this->request('GET', $url);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function apiPost(string $url, array $data = []): mixed
    {
        return $this->request('POST', $url, [
            'json' => $data,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function apiPut(string $url, array $data): mixed
    {
        return $this->request('PUT', $url, [
            'json' => $data,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function apiPatch(string $url, array $data): mixed
    {
        return $this->request('PATCH', $url, [
            'json' => $data,
        ]);
    }

    private function apiDelete(string $url): void
    {
        $this->request('DELETE', $url);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function request(string $method, string $url, array $options = []): mixed
    {
        $callerHeaders = [];
        if (isset($options['headers'])) {
            if (!is_array($options['headers'])) {
                throw new InvalidArgumentException('headers option must be an array');
            }
            $callerHeaders = $options['headers'];
        }

        $requestOptions = array_merge($options, [
            'headers' => array_merge(
                $callerHeaders,
                $this->authenticationStrategy->getAuthenticationHeaders(),
                [
                    'Accept-Encoding' => 'gzip',
                    'User-Agent' => $this->userAgent,
                ],
            ),
        ]);

        try {
            /**
             * @var ResponseInterface $response
             */
            $response = $this->client->request($method, $url, $requestOptions);
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $body = $response instanceof ResponseInterface ? json_decode((string) $response->getBody(), true) : [];

            if ($response && $response->getStatusCode() === 503) {
                throw new MaintenanceException($body['reason'] ?? 'Maintenance', $response->hasHeader('Retry-After') ? (string) $response->getHeader('Retry-After')[0] : null, $body);
            }

            throw new ClientException(
                $this->composeErrorMessage($e, $body),
                $response instanceof ResponseInterface ? $response->getStatusCode() : $e->getCode(),
                $e,
                $body['code'] ?? '',
                $body,
            );
        }

        if ($response->hasHeader('Content-Type') && $response->getHeader('Content-Type')[0] === 'application/json') {
            return json_decode((string) $response->getBody(), true);
        }

        return (string) $response->getBody();
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function composeErrorMessage(RequestException $requestException, ?array $body = null): string
    {
        if ($body !== null && isset($body['error'])) {
            $message = $body['error'];
            if (isset($body['errors'])) {
                $message .= "\nErrors:\n";
                foreach ($body['errors'] as $error) {
                    $message .= sprintf("\"%s\": %s\n", $error['key'], $error['message']);
                }
            }
            return $message;
        }
        return $requestException->getMessage();
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createGcsFileStorage(array $options): array
    {
        // no trailing slash: Symfony redirects a slashed GET but answers a slashed POST with 404
        return $this->apiPost('manage/file-storage-gcs', $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function rotateGcsFileStorageCredentials(int $fileStorageId, array $options): array
    {
        return $this->apiPost($this->encode('manage/file-storage-gcs/%s/credentials', $fileStorageId), $options);
    }

    /**
     * @return array<string, mixed>
     */
    public function listGcsFileStorage(): array
    {
        return $this->apiGet('manage/file-storage-gcs/');
    }

    /**
     * @return array<string, mixed>
     */
    public function setGcsFileStorageAsDefault(int $fileStorageId): array
    {
        return $this->apiPost($this->encode('manage/file-storage-gcs/%s/default', $fileStorageId));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function updateFileStorage(int $fileStorageId, array $options): array
    {
        return $this->apiPatch($this->encode('/manage/file-storage/%s', $fileStorageId), $options);
    }

    public function deleteFileStorage(int $fileStorageId): void
    {
        $this->apiDelete($this->encode('/manage/file-storage/%s', $fileStorageId));
    }

    /**
     * @param array<string, mixed> $params
     * @return array{
     *     data: list<array{id: int, name: string, isDeleted: bool}>,
     *     meta: array{
     *         total: int,
     *         limit: int,
     *         cursor: array{param: string, encoding: string, fields: list<array{name: string, type: string, nullable: bool}>, order: string},
     *     },
     *     links: array{self: string, first: string, next: string|null},
     * }
     */
    public function listFileStorageProjects(int $fileStorageId, array $params = []): array
    {
        return $this->apiGet($this->encode('/manage/file-storage/%s/projects', $fileStorageId) . '?' . http_build_query($params));
    }

    /**
     * @return array<string, mixed>
     */
    public function reactivateWorkspace(int $workspaceId): array
    {
        return $this->apiPost($this->encode('/manage/workspaces/%s/reactivate', $workspaceId));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listProjectRetentionWorkspaces(int $projectId, ?string $state = null): array
    {
        $url = $this->encode('/manage/projects/%s/workspaces', $projectId);
        if ($state !== null) {
            $url .= '?' . http_build_query(['state' => $state]);
        }
        return $this->apiGet($url);
    }

    /**
     * @return array{tables: list<array<string, mixed>>, buckets: list<array<string, mixed>>}
     */
    public function listRestorableObjects(int $projectId, ?string $bucketId = null): array
    {
        $url = $this->encode('/manage/projects/%s/restorable-objects', $projectId);
        if ($bucketId !== null) {
            $url .= '?' . http_build_query(['bucketId' => $bucketId]);
        }
        return $this->apiGet($url);
    }

    /**
     * Starts a restore of a table from Snowflake Time Travel and returns the storage job.
     *
     * @param array<string, mixed> $params source {bucketId, tableName, droppedOn?}, mode
     *     (undrop|undropAs|pointInTime|replace|pointInTimeInPlace), targetName?, timestamp?, reason
     * @return array<string, mixed>
     */
    public function createTableRestore(int $projectId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/table-restores', $projectId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function getTableRestore(int $projectId, int $jobId): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/table-restores/%s', $projectId, $jobId));
    }

    /**
     * Starts a restore of a dropped bucket from Snowflake Time Travel and returns the storage job.
     *
     * @param array<string, mixed> $params bucketId, droppedOn, reason
     * @return array<string, mixed>
     */
    public function createBucketRestore(int $projectId, array $params): array
    {
        return $this->apiPost($this->encode('/manage/projects/%s/bucket-restores', $projectId), $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function getBucketRestore(int $projectId, int $jobId): array
    {
        return $this->apiGet($this->encode('/manage/projects/%s/bucket-restores/%s', $projectId, $jobId));
    }
}
