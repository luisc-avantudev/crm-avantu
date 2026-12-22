<?php

namespace App\Domain\Communications\Jobs;

use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Communications\WhatsApp\BridgeConversations;
use App\Domain\Communications\WhatsApp\ConversationProvider;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Sends a file once Bridge finishes loading it into Meta, which it does in the
 * background. The tenant context comes from the job payload.
 */
class SendWhatsAppFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const SECONDS_BETWEEN_CHECKS = 4;

    /** About three minutes waiting for Bridge. */
    public int $tries = 45;

    public int $maxExceptions = 1;

    public function __construct(public readonly int $messageId, public readonly string $bridgeJobId) {}

    public function handle(TenantContext $context): void
    {
        $message = WhatsAppMessage::query()->find($this->messageId);
        if ($message === null || $message->status !== 'queued' || $message->bridge_message_id !== null) {
            return;
        }
        $provider = ConversationProvider::of($context->getOrFail());
        if (! $provider instanceof BridgeConversations) {
            $this->giveUp('La empresa dejó de usar Bridge antes de enviar el archivo.');

            return;
        }
        try {
            $sent = $provider->sendUploaded($message, $this->bridgeJobId);
        } catch (BridgeError $error) {
            // While only asking about the upload, Bridge being down is worth another try; nothing was sent yet.
            if ($error->httpStatus < 500 || isset($message->refresh()->media['id'])) {
                $this->giveUp($error->getMessage());

                return;
            }
            $sent = false;
        }
        if ($sent) {
            return;
        }
        if ($this->attempts() >= $this->tries) {
            $this->giveUp('Bridge no terminó de cargar el archivo. Intenta de nuevo.');

            return;
        }
        $this->release(self::SECONDS_BETWEEN_CHECKS);
    }

    public function failed(?Throwable $error): void
    {
        $this->giveUp('No se pudo enviar el archivo. Puede que sí haya llegado: revísalo antes de repetirlo.');
    }

    private function giveUp(string $reason): void
    {
        $message = WhatsAppMessage::query()->find($this->messageId);
        if ($message !== null && $message->status === 'queued' && $message->bridge_message_id === null) {
            $message->advanceTo('failed', $reason);
            $message->save();
        }
    }
}
