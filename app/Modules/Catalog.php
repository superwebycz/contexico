<?php

namespace App\Modules;

/**
 * The closed catalogues of the external API: scopes a module may request and events it may subscribe to.
 * A new scope or event is a change of the core.
 */
final class Catalog
{
    /**
     * @var array<string, 'low'|'medium'|'high'>
     */
    public const SCOPES = [
        'catalog:read' => 'low',
        'documents:read' => 'high',
        'files:read' => 'high',
        'search:read' => 'high',
        'approvals:read' => 'medium',
        'inbox:read' => 'medium',
        'inbox:text' => 'high',
        'inbox:suggest' => 'medium',
        'documents:create' => 'high',
        'documents:update' => 'high',
        'files:write' => 'high',
        'usage:write' => 'low',
        'stats:read' => 'medium',
    ];

    /**
     * Event type => the read scope a module needs to subscribe to it.
     *
     * @var array<string, string>
     */
    public const EVENTS = [
        'document.created' => 'documents:read',
        'document.updated' => 'documents:read',
        'document.submitted' => 'documents:read',
        'document.approved' => 'documents:read',
        'document.rejected' => 'documents:read',
        'file.attached' => 'documents:read',
        'file.text_extracted' => 'documents:read',
        'inbox.item_imported' => 'inbox:read',
        'inbox.item_text_ready' => 'inbox:read',
        'inbox.item_converted' => 'inbox:read',
    ];

    /**
     * Capabilities a module may offer (milestone 19): capability => the question the core asks the module about it
     * (through ModuleClient, only on an administrator's action). Milestone 20: reports for the administrator. Milestone 23:
     * the filter assistant of the Dokumenty list, on an action of any user of the list.
     *
     * @var array<string, string>
     */
    public const CAPABILITIES = [
        'linking_words' => 'POST <base>/linking-words',
        'reports' => 'POST <base>/reports, POST <base>/reports/result',
        'filter_assistant' => 'POST <base>/filter-assistant',
        'document_assistant' => 'POST <base>/document-assistant',
    ];
}
