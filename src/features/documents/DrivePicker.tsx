import { useEffect, useState } from 'react';
import { driveBrowse, type DriveItem } from './useDocuments';
import type { DriveExpect } from './DriveLinkField';

export const FOLDER = 'application/vnd.google-apps.folder';
export const GDOC = 'application/vnd.google-apps.document';
export const PDF = 'application/pdf';

export function driveIcon(mime: string): string {
  if (mime === FOLDER) return '📁';
  if (mime === GDOC) return '📄';
  if (mime === PDF) return '📕';
  if (mime.includes('spreadsheet')) return '📊';
  if (mime.startsWith('image/')) return '🖼️';
  if (mime.startsWith('audio/') || mime.startsWith('video/')) return '🎵';
  return '📎';
}

function selectable(mime: string, expect: DriveExpect): boolean {
  if (expect === 'folder') return false; // un dossier se choisit avec « Choisir ce dossier »
  if (expect === 'gdoc') return mime === GDOC;
  return mime === PDF || mime === GDOC;
}

function linkFor(item: { id: string; mime: string }): string {
  if (item.mime === FOLDER) return `https://drive.google.com/drive/folders/${item.id}`;
  if (item.mime === GDOC) return `https://docs.google.com/document/d/${item.id}/edit`;
  return `https://drive.google.com/file/d/${item.id}/view`;
}

const ROOTS = [
  { id: 'root', name: 'Mon Drive' },
  { id: 'shared', name: 'Partagés avec moi' },
];

/** Explorateur du Drive du compte du groupe : navigation, recherche, sélection d'un fichier ou d'un dossier. */
export function DrivePicker({
  title,
  expect,
  start,
  onPick,
  onClose,
}: {
  title: string;
  expect: DriveExpect;
  start?: string;
  onPick: (url: string) => void;
  onClose: () => void;
}) {
  const [folder, setFolder] = useState(start || 'root');
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [trail, setTrail] = useState<{ id: string; name: string }[]>([]);
  const [items, setItems] = useState<DriveItem[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    setItems(null);
    setError(null);
    driveBrowse(folder, q)
      .then((r) => {
        if (!live) return;
        setTrail(r.trail);
        setItems(r.items);
      })
      .catch(() => live && setError('Impossible de lire le Drive.'));
    return () => {
      live = false;
    };
  }, [folder, q]);

  // Recherche lancée après une courte pause de frappe.
  useEffect(() => {
    const t = setTimeout(() => setQ(search.trim().length >= 2 ? search.trim() : ''), 350);
    return () => clearTimeout(t);
  }, [search]);

  function open(id: string) {
    setSearch('');
    setQ('');
    setFolder(id);
  }

  const visible = (items ?? []).filter((i) => i.mime === FOLDER || expect !== 'folder');
  const current = trail[trail.length - 1];
  const canPickFolder = expect === 'folder' && !q && current && current.id !== 'shared';

  return (
    <div className="modal-backdrop" onClick={onClose}>
      <div className="modal stack drive-picker" onClick={(e) => e.stopPropagation()}>
        <div className="row between full">
          <h3>{title}</h3>
          <button className="btn small" aria-label="Fermer" onClick={onClose}>
            ✕
          </button>
        </div>

        <div className="row" style={{ gap: '0.4rem', flexWrap: 'wrap' }}>
          {ROOTS.map((r) => (
            <button
              key={r.id}
              type="button"
              className={`btn small ${!q && trail[0]?.id === r.id ? 'primary' : ''}`}
              onClick={() => open(r.id)}
            >
              {r.id === 'root' ? '🏠' : '👥'} {r.name}
            </button>
          ))}
          <input
            className="grow"
            type="search"
            placeholder="Rechercher par nom…"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            style={{ minWidth: '10rem' }}
          />
        </div>

        <nav className="drive-trail small" aria-label="Emplacement">
          {trail.map((t, i) => (
            <span key={t.id + i}>
              {i > 0 && <span className="muted"> › </span>}
              {i < trail.length - 1 && t.id !== 'search' ? (
                <button type="button" className="link-btn" onClick={() => open(t.id)}>
                  {t.name}
                </button>
              ) : (
                <strong>{t.name}</strong>
              )}
            </span>
          ))}
        </nav>

        <ul className="drive-list">
          {error && <li className="error">{error}</li>}
          {!error && items === null && <li className="muted">Chargement…</li>}
          {!error && items !== null && visible.length === 0 && (
            <li className="muted">{q ? 'Aucun résultat.' : expect === 'folder' ? 'Aucun sous-dossier.' : 'Dossier vide.'}</li>
          )}
          {visible.map((it) => {
            const isFolder = it.mime === FOLDER;
            const ok = selectable(it.mime, expect);
            return (
              <li key={it.id}>
                <button
                  type="button"
                  className={`drive-item ${!isFolder && !ok ? 'dim' : ''}`}
                  disabled={!isFolder && !ok}
                  title={!isFolder && !ok ? 'Type de fichier non utilisable ici' : undefined}
                  onClick={() => (isFolder ? open(it.id) : onPick(linkFor(it)))}
                >
                  <span aria-hidden>{driveIcon(it.mime)}</span>
                  <span className="drive-item-name">{it.name}</span>
                  <span className="muted small">
                    {isFolder ? '›' : it.modified ? new Date(it.modified).toLocaleDateString('fr-FR') : ''}
                  </span>
                </button>
              </li>
            );
          })}
        </ul>

        <div className="row between full">
          <span className="muted small">
            {expect === 'folder'
              ? 'Ouvre le dossier voulu, puis choisis-le.'
              : expect === 'gdoc'
                ? 'Clique sur un Google Doc pour le choisir.'
                : 'Clique sur un PDF (ou un Google Doc) pour le choisir.'}
          </span>
          <span className="row" style={{ gap: '0.4rem' }}>
            <button className="btn" onClick={onClose}>
              Annuler
            </button>
            {expect === 'folder' && (
              <button
                className="btn primary"
                disabled={!canPickFolder}
                onClick={() => current && onPick(linkFor({ id: current.id, mime: FOLDER }))}
              >
                Choisir « {current?.name ?? '…'} »
              </button>
            )}
          </span>
        </div>
      </div>
    </div>
  );
}
