/** Unique file names behind a value, in evidence order: the only thing a variant tooltip shows. */
export function sourceFiles(evidenceIds: string[], evidence: Record<string, { documentName?: string } | undefined>): string[] {
  const names: string[] = [];
  for (const id of evidenceIds) {
    const name = evidence[id]?.documentName;
    if (name && !names.includes(name)) names.push(name);
  }
  return names;
}
