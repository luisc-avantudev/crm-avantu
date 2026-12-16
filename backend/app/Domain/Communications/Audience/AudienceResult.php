<?php

namespace App\Domain\Communications\Audience;

/**
 * The resolved audience: who receives the campaign, who stays out as control
 * group and how many accounts were left out, by reason.
 */
final readonly class AudienceResult
{
    /** Reasons an account matched the filters but gets no message. */
    public const REASONS = [
        'no_contact' => 'Sin contactos',
        'no_consent' => 'Sin consentimiento para el canal',
        'no_address' => 'Sin celular o correo',
        'invalid_address' => 'Celular o correo inválido',
        'weekly_cap' => 'Llegó al tope semanal de mensajes',
        'duplicate' => 'Dato repetido en otra cuenta',
    ];

    /**
     * @param  list<array{account_id: int, account_name: string, contact_id: int, contact_name: string, address: string}>  $recipients
     * @param  list<array{account_id: int, account_name: string, contact_id: int, contact_name: string, address: string}>  $holdout
     * @param  array<string, int>  $excluded  reason => accounts
     */
    public function __construct(
        public string $channel,
        public int $matched,
        public array $recipients,
        public array $holdout,
        public array $excluded,
    ) {}

    public function excludedTotal(): int
    {
        return array_sum($this->excluded);
    }
}
