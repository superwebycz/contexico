<?php

namespace App\Enums;

/**
 * Why a bulk change of documents skips a document (milestone 31, T5, T7, T12), the code kept in
 * document_batch_items.reason and shown as dms.document_batches.reasons.<code>, for an undo as
 * dms.document_batches.undo_reasons.<code> where that text exists (DepartmentInactive: the original department,
 * refinement 13). The check of one document (App\Documents\DocumentBatchRules::check) gives the reasons from
 * Forbidden to Ours, in the order of its checks; ChangedSince and RequiredField come only with an undo (T12). The
 * processing of a change adds the reasons from OurCompanyMissing on (Naše firma emptied meanwhile, the document gone
 * from the list of the author, a deadlock after every attempt, an unexpected error, a stopped change, an author who
 * may no longer sign in) and maps a refusal of the services to the reasons above.
 */
enum DocumentBatchReason: string
{
    case Forbidden = 'forbidden';
    case State = 'state';
    case OtherType = 'other_type';
    case FieldMissing = 'field_missing';
    case FieldTypeDiffers = 'field_type_differs';
    case CounterpartiesOff = 'counterparties_off';
    case ChangedSince = 'changed_since';
    case InvalidValue = 'invalid_value';
    case RequiredField = 'required_field';
    case OtherFieldInvalid = 'other_field_invalid';
    case DepartmentInactive = 'department_inactive';
    case PartnerUnavailable = 'partner_unavailable';
    case Ours = 'ours';
    case OurCompanyMissing = 'our_company_missing';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case Error = 'error';
    case Stopped = 'stopped';
    case ActorInactive = 'actor_inactive';
}
