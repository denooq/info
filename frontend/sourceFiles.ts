type EvidenceLike = { documentId?: string; documentName?: string } | undefined;

/**
 * Unique source labels behind a value, in evidence order: the file name and, when known,
 * the document kind ("04021 Счет-фактура (инвойс)") the priority of the graph is built on.
 */
export function sourceFiles(evidenceIds: string[], evidence: Record<string, EvidenceLike>, kindOf?: (documentId: string) => string | undefined): string[] {
  const names: string[] = [];
  for (const id of evidenceIds) {
    const item = evidence[id];
    if (!item?.documentName) continue;
    const kind = item.documentId && kindOf ? kindOf(item.documentId) : undefined;
    const name = kind ? `${item.documentName} · ${kind}` : item.documentName;
    if (!names.includes(name)) names.push(name);
  }
  return names;
}

/** Maps a session document to "code name" of its recognised kind, using the document kinds catalog. */
export function documentKindLabels(documents: { id: string; documentKind?: string | null }[], kinds: { code: string; label: string }[] | undefined): (documentId: string) => string | undefined {
  const names = new Map((kinds ?? []).map(k => [k.code, k.label]));
  const byDocument = new Map(documents.map(d => [d.id, d.documentKind ?? null]));
  return documentId => {
    const code = byDocument.get(documentId);
    if (!code) return undefined;
    const name = names.get(code);
    return name ? `${code} ${name}` : code;
  };
}

/** Documents behind a value as links that open the stored file (design system, SourceButton). */
export function sourceLinks(evidenceIds: string[], evidence: Record<string, EvidenceLike>, kindOf?: (documentId: string) => string | undefined): { label: string; href: string | null }[] {
  const links: { label: string; href: string | null }[] = [];
  for (const id of evidenceIds) {
    const item = evidence[id];
    if (!item?.documentName) continue;
    const kind = item.documentId && kindOf ? kindOf(item.documentId) : undefined;
    const label = kind ? `${item.documentName} · ${kind}` : item.documentName;
    if (!links.some(link => link.label === label)) links.push({ label, href: item.documentId ? `/api/documents/${item.documentId}/file` : null });
  }
  return links;
}
