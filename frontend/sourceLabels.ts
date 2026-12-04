/** Short source names for variant buttons and source tooltips: document kind first, file name as the fallback. */
type Evidence = { documentId?: string | null; documentName?: string };
type SourceContext = {
  evidence: Record<string, Evidence | undefined>;
  documents: { id: string; name: string; documentKind?: string | null }[];
  kindLabels: { code: string; label: string }[];
};

/** Kinds that the short catalogue does not name but that appear in ordinary sets. */
const EXTRA_KIND_LABELS: Record<string, string> = { '04031': 'Счёт за перевозку' };

function withoutExtension(name: string): string {
  return name.replace(/\.[a-z0-9]{2,5}$/i, '').trim();
}

export function documentLabel(proof: Evidence, context: SourceContext): string {
  const file = context.documents.find(document => document.id === proof.documentId);
  const kind = file?.documentKind ?? null;
  if (kind) {
    const label = context.kindLabels.find(item => item.code === kind)?.label ?? EXTRA_KIND_LABELS[kind];
    if (label) return label;
    if (kind.startsWith('020')) return 'Транспортная накладная';
  }
  return withoutExtension(proof.documentName ?? file?.name ?? 'Документ');
}

/** "CMR, Инвойс" — each document kind once, in evidence order. */
export function sourceLabels(evidenceIds: string[], context: SourceContext): string {
  const labels: string[] = [];
  for (const id of evidenceIds) {
    const proof = context.evidence[id];
    if (!proof) continue;
    const label = documentLabel(proof, context);
    if (!labels.includes(label)) labels.push(label);
  }
  return labels.join(', ');
}

/** Unique file names of the sources, without pages or quotes. */
export function sourceFiles(evidenceIds: string[], context: SourceContext): string[] {
  const names: string[] = [];
  for (const id of evidenceIds) {
    const name = context.evidence[id]?.documentName;
    if (name && !names.includes(name)) names.push(name);
  }
  return names;
}
