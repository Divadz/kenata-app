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

export interface DocCheckItem {
  key: string;
  label: string;
  ok: boolean;
  detail: string;
}
export function checkDocSettings() {
  return api<{ configured: boolean; items: DocCheckItem[] }>('/documents/check');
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
