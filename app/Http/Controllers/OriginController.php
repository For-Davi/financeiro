<?php

namespace App\Http\Controllers;

use App\Domain\Enums\EntityKind;
use App\Http\Requests\Entities\OriginRequest;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Tela de origens: cartões, bancos e lotes (F6-06). */
class OriginController extends EntityController
{
    public function index(): Response
    {
        $origins = Origin::query()
            ->with('member:id,name,archived_at')
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Origin $origin): array => [
                'id' => $origin->id,
                'name' => $origin->name,
                'kind' => $origin->kind->value,
                'payday' => $origin->payday,
                'holder' => $origin->member === null ? null : $this->holder($origin->member),
                'archived_at' => $origin->archived_at?->toIso8601String(),
            ])
            ->all();

        // Quem pode ser escolhido como titular. Um titular arquivado segue na própria origem, mas não se escolhe.
        $holders = Member::query()->active()->orderBy('name')->orderBy('id')->get()
            ->map(fn (Member $member): array => $this->holder($member))
            ->all();

        return Inertia::render('origins/index', ['origins' => $origins, 'holders' => $holders]);
    }

    public function store(OriginRequest $request): RedirectResponse
    {
        return $this->createFrom($request);
    }

    public function update(OriginRequest $request, Origin $origin): RedirectResponse
    {
        return $this->updateFrom($request, $origin->id);
    }

    public function archive(Request $request, Origin $origin): RedirectResponse
    {
        return $this->archiveById($request->user(), $origin->id);
    }

    public function unarchive(Request $request, Origin $origin): RedirectResponse
    {
        return $this->unarchiveById($request->user(), $origin->id);
    }

    protected function kind(): EntityKind
    {
        return EntityKind::Origin;
    }

    protected function route(): string
    {
        return 'origins';
    }

    /** @return array{id: int, name: string, is_archived: bool} */
    private function holder(Member $member): array
    {
        return ['id' => $member->id, 'name' => $member->name, 'is_archived' => $member->isArchived()];
    }
}
