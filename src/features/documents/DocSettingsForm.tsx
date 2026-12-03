import { useEffect, useState } from 'react';
import type { DocSettings } from '../../types/models';
import { useGearItems } from '../gear/useGearItems';
import { checkDocSettings, updateDocSettings, useDocSettings, type DocCheckItem } from './useDocuments';

type StrKey = Exclude<keyof DocSettings, 'tags_sono_orga' | 'tags_sound_engineer' | 'tags_outdoor' | 'drive_configured'>;
type TagKey = 'tags_sono_orga' | 'tags_sound_engineer' | 'tags_outdoor';

const TAG_ROLES: { key: TagKey; label: string; help: string }[] = [
  { key: 'tags_sono_orga', label: "Sono fournie par l'organisateur", help: 'Sinon : Kenata fournit la sono.' },
  { key: 'tags_sound_engineer', label: 'Sonorisateur présent', help: "Ajoute 1 personne à l'équipe (et 1 GUSO)." },
  { key: 'tags_outdoor', label: 'Concert en plein air', help: 'Active les clauses plein air (intempéries…).' },
];

/** Réglages des devis et contrats : liens Drive, signataire, correspondance des tags matos. */
export function DocSettingsForm() {
  const { settings, loading, reload } = useDocSettings();
  const { items: gear } = useGearItems();
  const [f, setF] = useState<DocSettings>({});
  const [saved, setSaved] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [check, setCheck] = useState<DocCheckItem[] | null>(null);
  const [checking, setChecking] = useState(false);

  useEffect(() => {
    if (settings) setF(settings);
  }, [settings]);

  if (loading) return <p className="muted small">Chargement…</p>;

  const field = (k: StrKey, label: string, ph = '') => (
    <label className="field">
      <span>{label}</span>
      <input value={(f[k] as string | undefined) ?? ''} onChange={(e) => setF((p) => ({ ...p, [k]: e.target.value }))} placeholder={ph} />
    </label>
  );
  const toggleTag = (k: TagKey, id: string) =>
    setF((p) => {
      const cur = p[k] ?? [];
      return { ...p, [k]: cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id] };
    });

  async function save() {
    setBusy(true);
    setSaved(null);
    try {
      const { drive_configured: _ignored, ...patch } = f;
      void _ignored;
      await updateDocSettings(patch);
      setSaved('Enregistré ✓');
      await reload();
    } catch {
      setSaved('Erreur d’enregistrement');
    } finally {
      setBusy(false);
    }
  }
  async function runCheck() {
    setChecking(true);
    setCheck(null);
    try {
      const r = await checkDocSettings();
      setCheck(r.configured ? r.items : [{ key: 'x', label: 'Accès Drive', ok: false, detail: 'non configuré sur le serveur' }]);
    } catch {
      setCheck([{ key: 'x', label: 'Vérification', ok: false, detail: 'échec' }]);
    } finally {
      setChecking(false);
    }
  }

  return (
    <>
      <p className="muted small">
        Les devis et contrats sont générés à partir de modèles Google Docs du Drive du groupe, puis rangés dans le dossier
        Contrats. Colle les liens (bouton Partager › Copier le lien, ou l'adresse de la page).
      </p>
      {settings && !settings.drive_configured && (
        <p className="warn small">L'accès au Google Drive du groupe n'est pas encore configuré sur le serveur.</p>
      )}

      <h4>Google Drive</h4>
      {field('folder_url', 'Dossier où ranger les documents', 'https://drive.google.com/drive/folders/…')}
      {field('tpl_devis_url', 'Modèle de devis', 'https://docs.google.com/document/d/…')}
      {field('tpl_prive_url', 'Modèle de contrat : fête privée')}
      {field('tpl_petit_url', 'Modèle de contrat : petit événement')}
      {field('tpl_grand_url', 'Modèle de contrat : grand événement')}
      <div className="grid2">
        {field('rider_url', 'Fiche technique / rider (PDF)', 'https://drive.google.com/file/d/…')}
        {field('rider_version', 'Version du rider citée au contrat', 'version 2026.2')}
      </div>
      <div className="row" style={{ gap: '0.5rem', flexWrap: 'wrap' }}>
        <button className="btn small" onClick={runCheck} disabled={checking}>
          {checking ? 'Vérification…' : 'Vérifier les liens (enregistrés)'}
        </button>
      </div>
      {check && (
        <ul className="list small">
          {check.map((c) => (
            <li key={c.key}>
              <span>
                {c.ok ? '✅' : '⚠️'} {c.label}
              </span>
              <span className={c.ok ? 'muted' : 'warn'}>{c.detail}</span>
            </li>
          ))}
        </ul>
      )}

      <h4>Association</h4>
      <div className="grid2">
        {field('representative', 'Représentant (signataire)', 'Prénom NOM')}
        {field('representative_title', 'Qualité', 'président')}
      </div>
      <div className="grid2">
        {field('sign_city', 'Lieu de signature', 'Ploemeur')}
        {field('court', 'Tribunal compétent (grands événements)', 'Lorient')}
      </div>
      {field('listen_url', "Lien d'écoute (devis)", 'https://…')}
      <p className="muted small">Nom, adresse, SIRET, IBAN… : repris de la section Facturation.</p>

      <h4>Tags matos utilisés</h4>
      <p className="muted small">Coche, pour chaque rôle, le ou les tags de la checklist matos qui le signalent sur un concert.</p>
      {TAG_ROLES.map((r) => (
        <div key={r.key} className="field">
          <span>
            {r.label} <span className="muted small">· {r.help}</span>
          </span>
          {gear.length === 0 ? (
            <span className="muted small">Aucun tag : ajoute-les dans la section Matos.</span>
          ) : (
            <div className="chips">
              {gear.map((g) => {
                const on = (f[r.key] ?? []).includes(g.id);
                return (
                  <span key={g.id} className={`chip ${on ? 'on' : ''}`}>
                    <button type="button" className="chip-label" aria-pressed={on} onClick={() => toggleTag(r.key, g.id)}>
                      {g.label}
                    </button>
                  </span>
                );
              })}
            </div>
          )}
        </div>
      ))}

      <div className="row" style={{ marginTop: '0.6rem' }}>
        <button className="btn primary" onClick={save} disabled={busy}>
          {busy ? 'Enregistrement…' : 'Enregistrer'}
        </button>
        {saved && <span className="muted small">{saved}</span>}
      </div>
    </>
  );
}
