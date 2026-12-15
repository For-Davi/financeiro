<?php

namespace App\Http\Controllers;

use App\Domain\Enums\EntityKind;
use App\Http\Requests\Entities\MemberRequest;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Tela de devedores (F6-06). */
class MemberController extends EntityController
{
    public function index(): Response
    {
        $members = Member::query()
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Member $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'aliases' => array_values($member->aliases ?? []),
                'archived_at' => $member->archived_at?->toIso8601String(),
            ])
            ->all();

        return Inertia::render('members/index', ['members' => $members]);
    }

    public function store(MemberRequest $request): RedirectResponse
    {
        return $this->createFrom($request);
    }

    public function update(MemberRequest $request, Member $member): RedirectResponse
    {
        return $this->updateFrom($request, $member->id);
    }

    public function archive(Request $request, Member $member): RedirectResponse
    {
        return $this->archiveById($request->user(), $member->id);
    }

    public function unarchive(Request $request, Member $member): RedirectResponse
    {
        return $this->unarchiveById($request->user(), $member->id);
    }

    protected function kind(): EntityKind
    {
        return EntityKind::Member;
    }

    protected function route(): string
    {
        return 'members';
    }
}
