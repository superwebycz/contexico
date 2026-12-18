<?php

namespace App\Documents;

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one place that decides which documents a user sees (milestone 14, P-23). The administrator sees
 * everything. A role that sees all documents of its types (the default) shows its members every document of
 * an allowed type, whoever created it; without that permission the rules of milestones 3–8 apply (the
 * documents they created or where they are an approver), narrowed to the allowed types. A participant — the
 * author, an approver of the active step or whoever already decided a step — sees the document even when the
 * role does not allow its type (the approvers are chosen by the department, not by the type), but only where
 * the participation matters: the detail with attachments and history, Ke schválení, the activity. Lists,
 * groups, search and counts follow the role alone.
 */
class DocumentAccess
{
    /**
     * Documents the user may open: detail, attachments, history, actions, activity.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function visibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->isAdmin()) {
            return $query;
        }

        $types = $user->role->typeIds();
        $all = $user->role->sees_all_documents;
        if ($types === null) {
            return $all ? $query : $query->where(fn (Builder $visible) => $this->ownOrApprover($visible, $user));
        }

        return $query->where(fn (Builder $visible) => $visible
            ->where('documents.created_by', $user->id)
            ->orWhere(fn (Builder $allowed) => $allowed->whereIn('documents.document_type_id', $types)
                ->when(! $all, fn (Builder $mine) => $mine->whereExists(fn (QueryBuilder $step) => $this->approverOf($step, $user))))
            ->orWhereExists(fn (QueryBuilder $step) => $this->approverOf($step, $user)->where('s.status', 'active')->where('i.status', 'in_progress'))
            ->orWhereExists(fn (QueryBuilder $step) => $step->selectRaw('1')
                ->from('approval_steps as s')
                ->join('approval_instances as i', 'i.id', '=', 's.approval_instance_id')
                ->whereColumn('i.document_id', 'documents.id')
                ->where('s.decided_by', $user->id)));
    }

    /**
     * Documents the user finds in Dokumenty, in the groups of the menu, in search and in the counts.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function listedFor(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->isAdmin()) {
            return $query;
        }

        $types = $user->role->typeIds();

        return $query->when(! $user->role->sees_all_documents, fn (Builder $mine) => $mine->where(fn (Builder $visible) => $this->ownOrApprover($visible, $user)))
            ->when($types !== null, fn (Builder $allowed) => $allowed->whereIn('documents.document_type_id', $types ?? []));
    }

    /**
     * A module client with the right scope sees every document (milestone 9); roles do not apply to the
     * external API.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function forModule(Builder $query): Builder
    {
        return $query;
    }

    public function canView(?User $user, Document $document): bool
    {
        return $this->visibleTo(Document::query()->whereKey($document->id), $user)->exists();
    }

    /**
     * Whether the user may see and create documents of the type.
     */
    public function allowsType(User $user, int $typeId): bool
    {
        $types = $user->role->typeIds();

        return $types === null || in_array($typeId, $types, true);
    }

    public function showsType(User $user, int $typeId): bool
    {
        return $this->allowsType($user, $typeId) || $this->visibleTo(Document::query()->where('documents.document_type_id', $typeId), $user)->exists();
    }

    /**
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    private function ownOrApprover(Builder $query, User $user): Builder
    {
        return $query->where('documents.created_by', $user->id)
            ->orWhereExists(fn (QueryBuilder $step) => $this->approverOf($step, $user));
    }

    private function approverOf(QueryBuilder $step, User $user): QueryBuilder
    {
        return $step->selectRaw('1')
            ->from('approval_step_approvers as asa')
            ->join('approval_steps as s', 's.id', '=', 'asa.approval_step_id')
            ->join('approval_instances as i', 'i.id', '=', 's.approval_instance_id')
            ->whereColumn('i.document_id', 'documents.id')
            ->where('asa.user_id', $user->id);
    }
}
