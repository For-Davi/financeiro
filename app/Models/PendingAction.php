<?php

namespace App\Models;

use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Proposals\Proposal;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Proposta aguardando clique. A IA só cria estas linhas; quem grava no banco de domínio é o
 * PHP, depois da confirmação (PendingActionService, F2-05). O `id` é um UUID (v7, ordenável)
 * gerado pelo Eloquent e vai dentro do callback_data dos botões.
 */
class PendingAction extends Model
{
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'telegram_user_id',
        'chat_id',
        'message_id',
        'type',
        'payload',
        'status',
        'expires_at',
        'executed_at',
        'result',
    ];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'type' => PendingType::class,
            'payload' => 'array',
            'status' => PendingStatus::class,
            'expires_at' => 'datetime',
            'executed_at' => 'datetime',
            'result' => 'array',
        ];
    }

    /**
     * A proposta que o `payload` guarda, como objeto tipado (é daí que sai o preview).
     *
     * @throws InvalidProposalPayload se o payload não tem o formato do `type`
     */
    public function proposal(): Proposal
    {
        return $this->type->decode($this->payload);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(TelegramUser::class, 'telegram_user_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }
}
