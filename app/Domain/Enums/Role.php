<?php

namespace App\Domain\Enums;

/**
 * Papel de quem fala com o bot e de quem entra no painel web: os mesmos dois (admin faz
 * tudo; viewer só consulta e exporta). No bot a autoridade é o .env (config/financeiro.php),
 * não o banco: a tabela telegram_users é só registro. No painel o papel mora na coluna
 * `role` da tabela `users` (F6-02).
 */
enum Role: string
{
    case Admin = 'admin';
    case Viewer = 'viewer';

    /**
     * Resolve o papel pelo ID numérico do Telegram (nunca pelo username).
     * Admins são sempre permitidos, mesmo que não estejam em TELEGRAM_ALLOWED_IDS.
     * Retorna null para quem não está autorizado.
     */
    public static function forTelegramId(?int $id): ?self
    {
        if ($id === null) {
            return null;
        }

        if (in_array($id, config('financeiro.telegram.admin_ids', []), true)) {
            return self::Admin;
        }

        if (in_array($id, config('financeiro.telegram.allowed_ids', []), true)) {
            return self::Viewer;
        }

        return null;
    }

    /** Só admin escreve; viewer é somente leitura (PROJETO.md, seção 9). */
    public function canWrite(): bool
    {
        return $this === self::Admin;
    }
}
