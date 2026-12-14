<?php

namespace App\Models;

use App\Domain\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Quem entra no painel web (F6-02). Não é o `TelegramUser`: aquele é só o registro de quem fala com o bot.
 *
 * 🔒 `role` e `disabled_at` ficam FORA do `$fillable` de propósito: papel e desativação só mudam por código
 * explícito (`forceFill`), nunca por um `create($request->all())` esquecido.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Role $role
 * @property Carbon|null $disabled_at
 *
 * @use HasFactory<UserFactory>
 */
class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /** Sem papel informado, vale o menor poder (igual ao padrão da coluna). */
    protected $attributes = [
        'role' => 'viewer',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => Role::class,
            'disabled_at' => 'datetime',
        ];
    }

    /** O e-mail é o login: grava sem espaços nas pontas e em minúsculas, para `Ana@x.com` e `ana@x.com` serem a mesma conta. */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $valor): string => Str::lower(trim($valor)));
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /** @param Builder<User> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('disabled_at');
    }

    /**
     * 🔒 Manda o link de redefinição de senha (o `PasswordBroker` chama isto depois de criar o token). Dois cuidados,
     * os dois para a tela não denunciar quais e-mails têm conta:
     *
     * - conta desativada não recebe link (a resposta da tela é igual: `NeutralPasswordResetLinkResponse`);
     * - o envio fica para DEPOIS de a resposta sair (`defer`): um SMTP lento ou um erro de envio não pode aparecer
     *   só para quem tem conta (o broker já iguala o tempo do resto com um timebox de 200 ms). Se o envio falhar, o
     *   erro vai para o log e a pessoa pede de novo.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        if ($this->isDisabled()) {
            return;
        }

        defer(fn () => $this->notify(new ResetPassword($token)));
    }
}
