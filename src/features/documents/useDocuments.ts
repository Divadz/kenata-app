import { useCallback, useEffect, useState } from 'react';
import { api } from '../../api/client';
import type { ConcertDocument, ContractType, DocKind, DocPreview, DocSettings } from '../../types/models';

export const CONTRACT_LABELS: Record<ContractType, string> = {
  prive: 'Fête privée',
  petit: 'Petit événement (bar, plein air)',
  grand: 'Grand événement',
};

export function docLabel(d: Pick<ConcertDocument, 'kind' | 'contract_type'>): string {
  return d.kind === 'devis' ? 'Devis' : `Contrat ${CONTRACT_LABELS[d.contract_type ?? 'petit'].toLowerCase()}`;
}

export function useDocSettings() {
  const [settings, setSettings] = useState<DocSettings | null>(null);
  const [loading, setLoading] = useState(true);
  const reload = useCallback(async () => {
    try {
      setSettings(await api<DocSettings>('/documents/settings'));
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => {
    void reload();
  }, [reload]);
  return { settings, loading, reload };
}

export function updateDocSettings(patch: Partial<DocSettings>) {
  return api('/documents/settings', { method: 'PATCH', body: patch });
}

/** Description d'un lien Drive (nom, type, chemin), résolue par le serveur. */
export interface DriveInfo {
  id: string;
  name: string;
  mime: string;
  url: string;
  trashed: boolean;
  modified: string;
  path: string[];
  parent: string;
  can_add: boolean;
  can_copy: boolean;
}
export function driveInfo(url: string) {
  return api<DriveInfo>(`/documents/drive-info?url=${encodeURIComponent(url)}`);
}

export function useConcertDocuments(concertId: string) {
  const [docs, setDocs] = useState<ConcertDocument[]>([]);
  const [loading, setLoading] = useState(true);
  const reload = useCallback(async () => {
    try {
      setDocs(await api<ConcertDocument[]>(`/concerts/${concertId}/documents`));
    } finally {
      setLoading(false);
    }
  }, [concertId]);
  useEffect(() => {
    void reload();
  }, [reload]);
  return { docs, loading, reload };
}

export interface DocRequest {
  kind: DocKind;
  contract_type?: ContractType;
  amount?: string;
  sur_facture?: boolean;
}

export function previewDocument(concertId: string, r: DocRequest) {
  const q = new URLSearchParams({ kind: r.kind });
  if (r.contract_type) q.set('contract_type', r.contract_type);
  if (r.amount) q.set('amount', r.amount);
  if (r.sur_facture) q.set('sur_facture', '1');
  return api<DocPreview>(`/concerts/${concertId}/documents/preview?${q}`);
}

export function createDocument(concertId: string, r: DocRequest) {
  return api<{ id: string; name: string; gdoc_url: string; warnings: string[] }>(`/concerts/${concertId}/documents`, {
    method: 'POST',
    body: r,
  });
}

export function documentPdfUrl(id: string) {
  return `/api/documents/${id}/pdf`;
}

export function sendDocument(id: string, body: { to: string; subject: string; body: string; attach_rider: boolean }) {
  return api<{ ok: boolean; pdf_saved: boolean }>(`/documents/${id}/send`, { method: 'POST', body });
}

export function deleteDocument(id: string) {
  return api(`/documents/${id}`, { method: 'DELETE' });
}

export interface DriveItem {
  id: string;
  name: string;
  mime: string;
  modified: string;
}
/** Contenu d'un dossier du Drive du groupe ('root', 'shared' ou id), ou recherche par nom (q). */
export function driveBrowse(folder: string, q = '') {
  const p = new URLSearchParams(q ? { q } : { folder });
  return api<{ trail: { id: string; name: string }[]; items: DriveItem[] }>(`/documents/drive-browse?${p}`);
}
