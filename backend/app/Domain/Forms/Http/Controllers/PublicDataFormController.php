<?php

namespace App\Domain\Forms\Http\Controllers;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Forms\Actions\SubmitDataForm;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Forms\Models\DataFormLink;
use App\Domain\Forms\Support\FormFields;
use App\Domain\Forms\Support\FormVerification;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The public page of a personal form link (/f/{token} on the tenant's front), with
 * no login: the random token identifies the account. Before the customer passes the
 * check, nothing about the account is shown; after it, a short session (header
 * X-Form-Session) lets them see the data the form asks for and answer. Wrong answers
 * lock the link after DataFormLink::MAX_ATTEMPTS. See docs/formularios.md.
 *
 * @tags Formularios (público)
 */
class PublicDataFormController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function show(string $tenantSlug, string $token): JsonResponse
    {
        return $this->withLink($tenantSlug, $token, function (DataFormLink $link, Tenant $tenant): JsonResponse {
            if ($link->usable() && $link->opened_at === null) {
                $link->forceFill(['opened_at' => now()])->save();
            }
            $expected = FormVerification::expected($link->form, $link->account);

            return response()->json(['data' => [
                'state' => $link->usable() ? 'open' : $link->state(),
                'company' => $tenant->name,
                'title' => $link->form->title,
                'intro' => $link->form->intro,
                'verification' => $expected === null ? 'none' : $expected['mode'],
                'verification_hint' => $expected === null ? null : FormVerification::HINTS[$expected['mode']],
                'attempts_left' => max(0, DataFormLink::MAX_ATTEMPTS - $link->failed_attempts),
            ]]);
        });
    }

    public function verify(Request $request, string $tenantSlug, string $token): JsonResponse
    {
        $data = $request->validate(['code' => ['nullable', 'string', 'max:20']]);

        return $this->withLink($tenantSlug, $token, function (DataFormLink $link) use ($data): JsonResponse {
            abort_unless($link->usable(), 410, $this->closedMessage($link));
            $expected = FormVerification::expected($link->form, $link->account);
            if ($expected !== null && ! FormVerification::matches($expected['code'], (string) ($data['code'] ?? ''))) {
                $attempts = $link->failed_attempts + 1;
                $link->forceFill(['failed_attempts' => $attempts, 'locked_at' => $attempts >= DataFormLink::MAX_ATTEMPTS ? now() : null])->save();
                $left = max(0, DataFormLink::MAX_ATTEMPTS - $attempts);

                return response()->json([
                    'message' => $left === 0
                        ? 'El enlace se bloqueó por seguridad. Pide a la tienda uno nuevo.'
                        : 'Los dígitos no coinciden. Te quedan '.$left.' '.($left === 1 ? 'intento' : 'intentos').'.',
                    'attempts_left' => $left,
                ], 422);
            }

            $session = Str::random(48);
            $link->forceFill([
                'verified_at' => now(),
                'failed_attempts' => 0,
                'session_hash' => hash('sha256', $session),
                'session_expires_at' => now()->addMinutes(DataFormLink::SESSION_MINUTES),
            ])->save();

            return response()->json(['data' => ['session' => $session, ...$this->formData($link)]]);
        });
    }

    public function submit(Request $request, string $tenantSlug, string $token, SubmitDataForm $submit): JsonResponse
    {
        return $this->withLink($tenantSlug, $token, function (DataFormLink $link) use ($request, $submit): JsonResponse {
            abort_unless($link->usable(), 410, $this->closedMessage($link));
            $this->checkSession($link, (string) $request->header('X-Form-Session', ''));
            $answers = Validator::make($request->all(), FormFields::rules($link->form), [], $this->attributes($link->form))->validate();
            $result = $submit->handle($link, $answers);

            return response()->json(['data' => [
                'message' => $link->form->thanks ?: '¡Gracias! Recibimos tus datos.',
                ...$result,
                ...$this->formData($link->refresh()),
            ]]);
        });
    }

    /**
     * @param  callable(DataFormLink, Tenant): JsonResponse  $callback
     */
    private function withLink(string $tenantSlug, string $token, callable $callback): JsonResponse
    {
        abort_unless(strlen($token) === DataFormLink::TOKEN_LENGTH && ctype_alnum($token), 404, 'Este enlace no existe.');
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        abort_unless($tenant !== null && $tenant->isOperational(), 404, 'Este enlace no existe.');

        return $this->context->run($tenant, function (Tenant $tenant) use ($token, $callback): JsonResponse {
            $link = DataFormLink::query()->with(['form.objectType', 'account'])->where('token', $token)->first();
            abort_if($link === null || ! $link->form->is_active, 404, 'Este enlace no existe o ya no está disponible.');

            return $callback($link, $tenant);
        });
    }

    private function checkSession(DataFormLink $link, string $session): void
    {
        $valid = $session !== '' && $link->session_hash !== null && $link->session_expires_at !== null
            && $link->session_expires_at->isFuture() && hash_equals($link->session_hash, hash('sha256', $session));
        abort_unless($valid, 401, 'Tu sesión venció. Vuelve a verificar tus datos para continuar.');
    }

    private function closedMessage(DataFormLink $link): string
    {
        return match ($link->state()) {
            'expired' => 'Este enlace ya venció. Pide a la tienda uno nuevo.',
            'locked' => 'Este enlace se bloqueó por seguridad. Pide a la tienda uno nuevo.',
            default => 'Este enlace ya no está disponible.',
        };
    }

    /** @return array<string, mixed> the questions, with the customer's current answers (only after the check) */
    private function formData(DataFormLink $link): array
    {
        $form = $link->form;
        $account = $link->account;
        $type = $form->objectType;
        $objectFields = FormFields::objectFields($form);
        $keys = array_column($objectFields, 'key');

        return [
            'customer' => $this->firstName($account),
            'thanks' => $form->thanks,
            'account_fields' => array_map(fn (array $field) => [...$field, 'value' => $this->accountValue($account, $field['key'])], FormFields::accountFields($form)),
            'object' => $type === null ? null : [
                'label' => $type->label,
                'plural_label' => $type->plural_label,
                'allow_multiple' => $form->allow_multiple,
                'fields' => $objectFields,
                'records' => CustomRecord::query()->where('object_type_id', $type->id)->where('account_id', $account->id)->orderBy('id')->limit(20)->get()
                    ->map(fn (CustomRecord $record) => ['id' => $record->id, 'data' => array_intersect_key($record->data ?? [], array_flip($keys))])
                    ->values(),
            ],
            'submitted_at' => $link->submitted_at?->toIso8601String(),
        ];
    }

    private function accountValue(Account $account, string $key): mixed
    {
        return str_starts_with($key, 'fields.') ? ($account->custom_fields[substr($key, 7)] ?? null) : $account->getAttribute($key);
    }

    private function firstName(Account $account): string
    {
        $contact = $account->contacts()->orderBy('id')->value('first_name');

        return trim((string) ($contact ?: strtok($account->name, ' ')));
    }

    /** @return array<string, string> */
    private function attributes(DataForm $form): array
    {
        $names = [];
        foreach (FormFields::accountFields($form) as $field) {
            $names['account.'.$field['key']] = mb_strtolower($field['label']);
        }
        foreach (FormFields::objectFields($form) as $field) {
            $names['records.*.data.'.$field['key']] = mb_strtolower($field['label']);
        }

        return $names;
    }
}
