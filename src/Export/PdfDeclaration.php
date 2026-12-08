<?php
declare(strict_types=1);
namespace Customs\Export;

/** PDF of the declaration for the export bundle: the same printed form as the «Декларация» step. */
final class PdfDeclaration
{
    /** Accepts a full session state or confirmed snapshot data (draft + calculation). */
    public function render(array $snapshot, string $scratch): string
    {
        $state = [...$snapshot,
            'dataRevision' => $snapshot['dataRevision'] ?? ($snapshot['calculation']['dataRevision'] ?? 0),
            'evidence' => $snapshot['evidence'] ?? [], 'candidates' => $snapshot['candidates'] ?? []];
        return (new DeclarationPrint())->render($state, $scratch);
    }
}
