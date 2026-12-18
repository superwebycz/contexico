<?php

namespace App\Http\Controllers\Web;

use App\Documents\Counterparties;
use App\Documents\FileInspector;
use App\Documents\FileTypes;
use App\Http\Controllers\Controller;
use App\Search\DocumentSearch;
use Illuminate\Contracts\View\View;

class DocumentPageController extends Controller
{
    public function index(): View
    {
        return view('documents.index', ['counterpartyMin' => DocumentSearch::minTokenSize()]);
    }

    public function create(): View
    {
        return $this->withLimits(view('documents.form', ['documentId' => null]));
    }

    public function show(int $documentId): View
    {
        return $this->withLimits(view('documents.show', ['documentId' => $documentId, 'counterpartyLimits' => ['min' => DocumentSearch::minTokenSize(), 'max' => Counterparties::MAX_CHOSEN]]));
    }

    public function edit(int $documentId): View
    {
        return $this->withLimits(view('documents.form', ['documentId' => $documentId]));
    }

    private function withLimits(View $view): View
    {
        $extensions = FileTypes::allowed();
        if (in_array('jpg', $extensions, true)) {
            $extensions[] = 'jpeg';
        }

        return $view->with('limits', $this->limits())->with('uploadLimits', [
            'extensions' => $extensions,
            'max_bytes' => FileInspector::maxBytes(),
            'count' => (int) config('contexico.documents.max_files'),
        ]);
    }

    /**
     * @return array{types: string, size: float, count: int}
     */
    private function limits(): array
    {
        return [
            'types' => implode(', ', FileTypes::allowed()),
            'size' => round((int) config('contexico.documents.max_file_size_kb') / 1024, 1),
            'count' => (int) config('contexico.documents.max_files'),
        ];
    }
}
