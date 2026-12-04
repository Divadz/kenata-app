import { useEffect, useState } from 'react';
import type { DocSettings } from '../../types/models';
import { useGearItems } from '../gear/useGearItems';
import { DriveLinkField } from './DriveLinkField';
import { MAIL_DEFAULTS, MAIL_VARS, type MailKey, updateDocSettings, useDocSettings } from './useDocuments';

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

  useEffect(() => {
    if (settings) setF(settings);
  }, [settings]);

  if (loading) return <p className="muted small">Chargement…</p>;

  const field = (k: StrKey, label: string, ph = '') => (
    <label className="field full">
      <span>{label}</span>
      <input value={(f[k] as string | undefined) ?? ''} onChange={(e) => setF((p) => ({ ...p, [k]: e.target.value }))} placeholder={ph} />
    </label>
  );
  const toggleTag = (k: TagKey, id: string) =>
    setF((p) => {
      const cur = p[k] ?? [];
      return { ...p, [k]: cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id] };
    });

  // Un texte de mail resté identique au texte par défaut n'est pas enregistré : il suivra ses évolutions.
  const mailValue = (k: MailKey) => (f[k] ?? '').trim() || MAIL_DEFAULTS[k];
  const setMail = (k: MailKey, v: string) => setF((p) => ({ ...p, [k]: v.trim() === MAIL_DEFAULTS[k] ? '' : v }));
  const mailBlock = (kind: 'devis' | 'contrat', title: string) => {
    const sk = `mail_${kind}_subject` as const;
    const bk = `mail_${kind}_body` as const;
    const custom = !!((f[sk] ?? '').trim() || (f[bk] ?? '').trim());
    return (
      <div className="stack full" style={{ gap: '0.4rem', marginBottom: '0.8rem' }}>
        <div className="row between full">
          <strong>{title}</strong>
          {custom ? (
            <button type="button" className="btn small" onClick={() => setF((p) => ({ ...p, [sk]: '', [bk]: '' }))}>
              Rétablir le texte par défaut
            </button>
          ) : (
            <span className="muted small">texte par défaut</span>
          )}
        </div>
        <label className="field full">
          <span>Objet</span>
          <input value={mailValue(sk)} onChange={(e) => setMail(sk, e.target.value)} />
        </label>
        <label className="field full">
          <span>Message</span>
          <textarea rows={9} value={mailValue(bk)} onChange={(e) => setMail(bk, e.target.value)} />
        </label>
      </div>
    );
  };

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
  return (
    <>
      <p className="muted small">
        Les devis et contrats sont générés à partir de modèles Google Docs du Drive du groupe, puis rangés dans le dossier
        Contrats. Choisis chaque document dans le Drive (ou colle son lien).
      </p>
      {settings && !settings.drive_configured && (
        <p className="warn small">L'accès au Google Drive du groupe n'est pas encore configuré sur le serveur.</p>
      )}

      <h4>Google Drive</h4>
      {(
        [
          ['folder_url', 'Dossier où ranger les documents', 'folder'],
          ['tpl_devis_url', 'Modèle de devis', 'gdoc'],
          ['tpl_prive_url', 'Modèle de contrat : fête privée', 'gdoc'],
          ['tpl_petit_url', 'Modèle de contrat : petit événement', 'gdoc'],
          ['tpl_grand_url', 'Modèle de contrat : grand événement', 'gdoc'],
          ['rider_url', 'Fiche technique / rider', 'pdf'],
        ] as const
      ).map(([k, label, expect]) => (
        <DriveLinkField
          key={k}
          label={label}
          expect={expect}
          value={f[k] ?? ''}
          saved={settings?.[k] ?? ''}
          onChange={(v) => setF((p) => ({ ...p, [k]: v }))}
        />
      ))}
      {field('rider_version', 'Version du rider citée au contrat', 'version 2026.2')}

      <h4>Mails d'envoi</h4>
      <p className="muted small">
        Texte proposé à l'envoi d'un devis ou d'un contrat ; il reste modifiable avant chaque envoi. Variables :{' '}
        {MAIL_VARS.map((v, i) => (
          <span key={v.name}>
            {i > 0 && ', '}
            <code>{`{${v.name}}`}</code> {v.help}
          </span>
        ))}
        .
      </p>
      {mailBlock('devis', 'Devis')}
      {mailBlock('contrat', 'Contrat (envoyé avec le rider)')}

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
