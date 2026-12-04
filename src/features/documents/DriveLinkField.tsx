import { useEffect, useState } from 'react';
import { ApiError } from '../../api/client';
import { driveInfo, type DriveInfo } from './useDocuments';
import { DrivePicker, FOLDER, GDOC, PDF, driveIcon } from './DrivePicker';

export type DriveExpect = 'folder' | 'gdoc' | 'pdf';

function typeLabel(mime: string): string {
  if (mime === FOLDER) return 'Dossier';
  if (mime === GDOC) return 'Google Docs';
  if (mime === PDF) return 'PDF';
  return mime.split('/').pop()?.replace('vnd.google-apps.', 'Google ') ?? 'Fichier';
}

/** Problème éventuel : type inattendu, corbeille, droits insuffisants. */
function problem(i: DriveInfo, expect: DriveExpect): string | null {
  if (i.trashed) return 'Ce fichier est dans la corbeille du Drive.';
  if (expect === 'folder' && i.mime !== FOLDER) return 'Un dossier est attendu ici.';
  if (expect === 'gdoc' && i.mime !== GDOC)
    return 'Un Google Doc est attendu (un fichier Word doit être ouvert puis enregistré au format Google Docs).';
  if (expect === 'pdf' && i.mime !== PDF && i.mime !== GDOC) return 'Un PDF (ou un Google Doc) est attendu.';
  if (expect === 'folder' && !i.can_add) return 'Le compte du groupe ne peut pas ajouter de fichiers dans ce dossier.';
  if (expect === 'gdoc' && !i.can_copy) return 'Le compte du groupe ne peut pas copier ce modèle.';
  return null;
}

const ERR: Record<string, string> = {
  invalid_link: "Ce n'est pas un lien Google Drive reconnu.",
  not_found: 'Introuvable, ou non partagé avec le compte du groupe.',
  drive_not_configured: "L'accès au Drive n'est pas configuré sur le serveur.",
};

/**
 * Lien Drive des Réglages : affiché par son nom, son type et son chemin.
 * « Parcourir » ouvre l'explorateur du Drive du groupe ; « Coller un lien » reste possible.
 */
export function DriveLinkField({
  label,
  expect,
  value,
  saved,
  onChange,
}: {
  label: string;
  expect: DriveExpect;
  value: string;
  saved: string;
  onChange: (v: string) => void;
}) {
  const [pasting, setPasting] = useState(false);
  const [picking, setPicking] = useState(false);
  const [info, setInfo] = useState<DriveInfo | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    const url = value.trim();
    setInfo(null);
    setError(null);
    if (!url) {
      setLoading(false);
      return;
    }
    let live = true;
    setLoading(true);
    const t = setTimeout(() => {
      driveInfo(url)
        .then((i) => live && setInfo(i))
        .catch((e) => live && setError((e instanceof ApiError && ERR[e.message]) || 'Impossible de lire ce lien.'))
        .finally(() => live && setLoading(false));
    }, 400);
    return () => {
      live = false;
      clearTimeout(t);
    };
  }, [value]);

  const pb = info ? problem(info, expect) : null;
  const unsaved = value.trim() !== saved.trim();
  // L'explorateur s'ouvre dans le dossier parent du fichier actuel.
  const start = info ? (info.parent || 'root') : undefined;

  return (
    <div className="field drive-field">
      <span>
        {label}
        {unsaved && (
          <span className="badge" style={{ marginLeft: '0.4rem' }}>
            non enregistré
          </span>
        )}
      </span>

      {value.trim() ? (
        <div className={`drive-card ${pb || error ? 'bad' : ''}`}>
          {loading && <span className="muted small drive-main">Lecture du lien…</span>}
          {!loading && error && <span className="warn small drive-main">⚠️ {error}</span>}
          {!loading && info && (
            <>
              <span className="drive-icon" aria-hidden>
                {driveIcon(info.mime)}
              </span>
              <span className="drive-main">
                <a href={info.url} target="_blank" rel="noreferrer" className="drive-name">
                  {info.name}
                </a>
                <span className="muted small">{info.path.join(' › ') || '—'}</span>
                <span className="muted small">
                  {typeLabel(info.mime)}
                  {info.modified && ` · modifié le ${new Date(info.modified).toLocaleDateString('fr-FR')}`}
                </span>
                {pb && <span className="warn small">⚠️ {pb}</span>}
              </span>
            </>
          )}
        </div>
      ) : (
        <span className="muted small">Non renseigné.</span>
      )}

      <div className="row" style={{ gap: '0.4rem', flexWrap: 'wrap', marginTop: '0.35rem' }}>
        <button type="button" className="btn small primary" onClick={() => setPicking(true)}>
          📂 {value.trim() ? 'Changer' : 'Choisir'} dans le Drive
        </button>
        <button type="button" className="btn small" onClick={() => setPasting((p) => !p)}>
          {pasting ? 'Masquer le lien' : '🔗 Coller un lien'}
        </button>
      </div>

      {pasting && (
        <input
          value={value}
          autoFocus
          onChange={(e) => onChange(e.target.value)}
          placeholder={
            expect === 'folder'
              ? 'https://drive.google.com/drive/folders/…'
              : expect === 'gdoc'
                ? 'https://docs.google.com/document/d/…'
                : 'https://drive.google.com/file/d/…'
          }
        />
      )}

      {picking && (
        <DrivePicker
          title={label}
          expect={expect}
          start={start}
          onClose={() => setPicking(false)}
          onPick={(url) => {
            onChange(url);
            setPicking(false);
            setPasting(false);
          }}
        />
      )}
    </div>
  );
}
