<?php

declare(strict_types=1);

namespace Kelpie\Service\Alert;

use Kelpie\Service\Alert\AlertWebhookSourceServiceInterface as AlertWebhookSourceService;
use Psr\Log\LoggerInterface as Logger;
use Throwable;
use Ubix\Service\Vault\VaultService;

/**
 * The alerts webhook: `KELPIE_ALERTS_WEBHOOK_URL` when set, else the `alerts_webhook_url` key of uBixVault's
 * `secret/ubixcore/discord`, the same secret the uBixCore pipeline's `discord alerts` helper reads
 *
 * The Vault read logs in with the pod's service account (`VAULT_K8S_ROLE`), reads the one secret and revokes the token.
 * The URL is kept for the life of the process; a failed read is tried again on the next alert. Only a Discord webhook
 * URL is accepted, so a wrong value cannot send alerts anywhere else.
 *
 * @see \Kelpie\Tests\Service\Alert\VaultAlertWebhookSourceServiceTest PHPUnit test case
 */
final class VaultAlertWebhookSourceService implements AlertWebhookSourceService
{
    public const string SECRET_PATH = 'ubixcore/discord';

    public const string SECRET_KEY = 'alerts_webhook_url';

    private const string SERVICE_ACCOUNT_JWT = '/var/run/secrets/kubernetes.io/serviceaccount/token';

    private ?string $cached = null;

    /**
     * Constructor
     *
     * @param Logger       $logger       Logger
     * @param VaultService $vault        The uBixVault client
     * @param string       $override     The URL from `KELPIE_ALERTS_WEBHOOK_URL`; empty to read uBixVault
     * @param string       $vaultAddress The uBixVault address, `VAULT_ADDR`
     * @param string       $vaultRole    The Kubernetes auth role, `VAULT_K8S_ROLE`
     * @param string       $jwtPath      The pod's service-account token
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly VaultService $vault,
        private readonly string $override = '',
        private readonly string $vaultAddress = '',
        private readonly string $vaultRole = '',
        private readonly string $jwtPath = self::SERVICE_ACCOUNT_JWT,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function url(): ?string
    {
        if ($this->cached !== null) {
            return $this->cached;
        }

        $url = $this->override !== '' ? $this->override : $this->fromVault();
        if ($url === null) {
            return null;
        }
        if (preg_match('#^https://(discord\.com|discordapp\.com)/api/webhooks/\d+/[\w-]+$#', $url) !== 1) {
            $this->logger->warning('Alerts webhook is not a Discord webhook URL, no alert sent');

            return null;
        }

        $this->cached = $url;

        return $url;
    }

    /**
     * @return ?string The URL from uBixVault, null when it cannot be read
     */
    private function fromVault(): ?string
    {
        if ($this->vaultAddress === '' || $this->vaultRole === '' || !is_readable($this->jwtPath)) {
            $this->logger->warning('Alerts webhook: no KELPIE_ALERTS_WEBHOOK_URL, and no VAULT_ADDR, VAULT_K8S_ROLE or service-account token to read it');

            return null;
        }

        $token = null;
        try {
            $token  = $this->vault->loginKubernetes($this->vaultAddress, $this->vaultRole, (string) file_get_contents($this->jwtPath));
            $secret = $this->vault->readKvV2Secret($this->vaultAddress, $token, self::SECRET_PATH);
            $url    = $secret[self::SECRET_KEY] ?? '';
            if ($url === '') {
                $this->logger->warning('Alerts webhook: ' . self::SECRET_KEY . ' is not in secret/' . self::SECRET_PATH);
            }

            return $url === '' ? null : $url;
        } catch (Throwable $e) {
            $this->logger->warning('Alerts webhook: uBixVault read failed', ['error' => $e->getMessage(), 'path' => 'secret/' . self::SECRET_PATH]);

            return null;
        } finally {
            if ($token !== null) {
                try {
                    $this->vault->revokeSelf($this->vaultAddress, $token);
                } catch (Throwable $e) {
                    $this->logger->info('Alerts webhook: token revoke failed, it expires on its own', ['error' => $e->getMessage()]);
                }
            }
        }
    }
}
