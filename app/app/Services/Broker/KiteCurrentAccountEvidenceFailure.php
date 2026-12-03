<?php

namespace App\Services\Broker;

use RuntimeException;

/** Fixed, local failure categories safe for operator output. */
final class KiteCurrentAccountEvidenceFailure extends RuntimeException
{
    public readonly string $reason;
    public const SESSION_UNUSABLE = 'session_unusable';
    public const SESSION_CHANGED = 'session_changed';
    public const CONFIGURATION_REJECTED = 'configuration_rejected';
    public const PROVIDER_REQUEST_FAILED = 'provider_request_failed';
    public const PROVIDER_AUTH_REJECTED = 'provider_auth_rejected';
    public const PROVIDER_STATUS_REJECTED = 'provider_status_rejected';
    public const PROVIDER_SHAPE_REJECTED = 'provider_shape_rejected';
    public const PROVIDER_IDENTITY_MISMATCH = 'provider_identity_mismatch';
    public const OBSERVATION_TIME_REJECTED = 'observation_time_rejected';

    private const ALLOWED = [
        self::SESSION_UNUSABLE,
        self::SESSION_CHANGED,
        self::CONFIGURATION_REJECTED,
        self::PROVIDER_REQUEST_FAILED,
        self::PROVIDER_AUTH_REJECTED,
        self::PROVIDER_STATUS_REJECTED,
        self::PROVIDER_SHAPE_REJECTED,
        self::PROVIDER_IDENTITY_MISMATCH,
        self::OBSERVATION_TIME_REJECTED,
    ];

    public function __construct(string $reason, ?string $legacyMessage = null)
    {
        $this->reason = in_array($reason, self::ALLOWED, true) ? $reason : 'unexpected_failure';

        $legacyMessages = [
            self::SESSION_UNUSABLE => 'session_unavailable',
            self::PROVIDER_AUTH_REJECTED => 'provider_response_rejected',
            self::PROVIDER_STATUS_REJECTED => 'provider_response_rejected',
        ];
        parent::__construct($legacyMessage ?? $legacyMessages[$this->reason] ?? $this->reason);
    }
}
