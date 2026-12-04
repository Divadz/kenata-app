import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ApiError } from '../../api/client';
import type { ConcertDetail, ConcertDocument, ContractType, DocKind, DocPreview } from '../../types/models';
import { useBilling } from '../billing/useBilling';
import {
  CONTRACT_LABELS,
  createDocument,
  deleteDocument,
  docLabel,
  documentPdfUrl,
  previewDocument,
  sendDocument,
  useConcertDocuments,
  useDocSettings,
} from './useDocuments';

function todayISO(): string {
  const d = new Date();
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}
function frDate(iso?: string | null): string {
  if (!iso) return '';
  return new Date(iso.slice(0, 10) + 'T00:00:00').toLocaleDateString('fr-FR');
}
function parseAmount(s?: string | null): number {
  if (!s) return 0;
  const m = s.match(/\d[\d\s]*(?:[.,]\d+)?/);
  if (!m) return 0;
  const n = parseFloat(m[0].replace(/\s/g, '').replace(',', '.'));
  return Number.isNaN(n) ? 0 : n;
}

const ERRORS: Record<string, string> = {
  drive_not_configured: "L'accès au Google Drive du groupe n'est pas configuré sur le serveur.",
  documents_not_configured: 'Renseigne le dossier et les modèles dans Réglages › Devis & contrats.',
  drive_auth_failed: "Google a refusé l'accès au Drive du groupe (autorisation expirée ?).",
  drive_not_found: 'Modèle ou dossier introuvable sur le Drive : vérifie les liens dans les Réglages.',
  drive_unreachable: 'Google Drive injoignable, réessaie dans un instant.',
  rider_not_configured: 'Le lien du rider n’est pas renseigné dans les Réglages.',
  invalid_recipient: 'Adresse email invalide.',
  empty_message: 'Objet et message obligatoires.',
  smtp_not_configured: "L'envoi d'emails n'est pas configuré.",
};
const errText = (e: unknown, fallback: string) =>
  (e instanceof ApiError && ERRORS[e.message]) || fallback;

/** Devis et contrats du concert (owner) : infos contrat, génération, envoi, contrat signé. */
export function DocumentsPanel({
  concert,
  groupName,
  onPatch,
  canEdit = true,
}: {
  concert: ConcertDetail;
  groupName: string;
  onPatch: (patch: Partial<ConcertDetail>) => void;
  /** Owner et admins : saisir, générer, envoyer. Les membres consultent. */
  canEdit?: boolean;
}) {
  const { docs, reload } = useConcertDocuments(concert.id);
  const [genKind, setGenKind] = useState<DocKind | null>(null);
  const [sendTarget, setSendTarget] = useState<ConcertDocument | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [address, setAddress] = useState(concert.contacts?.contract_address ?? '');
  const [signer, setSigner] = useState(concert.contract_signer ?? '');
  const [sets, setSets] = useState(concert.sets_info ?? '');
  const [soundFee, setSoundFee] = useState(concert.guso_sound_fee != null ? String(concert.guso_sound_fee) : '');

  const orgName = concert.contacts?.org?.name ?? '';
  const hasContract = docs.some((d) => d.kind === 'contrat');
  const contractSent = docs.some((d) => d.kind === 'contrat' && d.sent_at);

  async function remove(d: ConcertDocument) {
    if (!confirm(`Supprimer « ${d.name} » ? Le Google Doc sera mis à la corbeille du Drive.`)) return;
    setMsg(null);
    try {
      await deleteDocument(d.id);
      await reload();
    } catch (e) {
      setMsg(errText(e, 'Échec de la suppression.'));
    }
  }

  return (
    <div className="card form full">
      <h3>Devis & contrats</h3>

      <label className="field full">
        <span>Adresse contrat (organisateur)</span>
        <textarea
          rows={3}
          placeholder="Raison sociale, adresse complète, SIRET… (bloc « organisateur » du devis et du contrat)"
          value={address}
          readOnly={!canEdit}
          onChange={(e) => setAddress(e.target.value)}
          onBlur={() => {
            if (address === (concert.contacts?.contract_address ?? '')) return;
            onPatch({ contacts: { ...(concert.contacts ?? {}), contract_address: address } });
          }}
        />
      </label>
      <div className="grid2">
        <label className="field">
          <span>Signataire côté organisateur</span>
          <input
            value={signer}
            readOnly={!canEdit}
            placeholder={orgName || 'Nom, qualité'}
            onChange={(e) => setSigner(e.target.value)}
            onBlur={() => onPatch({ contract_signer: signer.trim() || null })}
          />
          <span className="muted small">
            {signer.trim() ? 'Figure sur le contrat.' : orgName ? `Vide : « ${orgName} » (contact organisateur).` : 'Aucun contact organisateur.'}
          </span>
        </label>
        <label className="field">
          <span>Sets (facultatif)</span>
          <input
            value={sets}
            readOnly={!canEdit}
            placeholder="ex. 2 sets de 1h"
            onChange={(e) => setSets(e.target.value)}
            onBlur={() => onPatch({ sets_info: sets.trim() || null })}
          />
        </label>
      </div>
      {concert.fee_guso && (
        <label className="field">
          <span>GUSO du sonorisateur (facultatif, €)</span>
          <input
            inputMode="decimal"
            value={soundFee}
            readOnly={!canEdit}
            placeholder="Vide = part égale"
            onChange={(e) => setSoundFee(e.target.value)}
            onBlur={() => {
              const v = parseFloat(soundFee.replace(',', '.'));
              onPatch({ guso_sound_fee: Number.isFinite(v) && v > 0 ? v : null });
            }}
          />
        </label>
      )}

      {docs.length > 0 ? (
        <ul className="list">
          {docs.map((d) => (
            <li key={d.id} className="invoice-row">
              <div className="row between full">
                <span>
                  <strong>{docLabel(d)}</strong> · {frDate(d.created_at)}
                  {d.amount != null && ` · ${d.amount.toLocaleString('fr-FR')} €`}
                  {d.sent_at ? (
                    <span className="badge ok-text" style={{ marginLeft: '0.35rem' }} title={d.sent_to ?? ''}>
                      envoyé le {frDate(d.sent_at)}
                    </span>
                  ) : (
                    <span className="badge" style={{ marginLeft: '0.35rem' }}>
                      non envoyé
                    </span>
                  )}
                </span>
              </div>
              <span className="muted small" title="Dans le dossier Contrats du Drive">
                📄 {d.name}
              </span>
              <div className="row" style={{ gap: '0.4rem', flexWrap: 'wrap' }}>
                <a className="btn small" href={documentPdfUrl(d.id)} target="_blank" rel="noreferrer">
                  PDF
                </a>
                {canEdit && (
                  <>
                    <a className="btn small" href={d.gdoc_url} target="_blank" rel="noreferrer" title="Relire ou retoucher avant l'envoi">
                      ✎ Google Doc
                    </a>
                    <button className="btn small primary" onClick={() => setSendTarget(d)}>
                      ✉ Envoyer
                    </button>
                    <button className="btn small danger" onClick={() => remove(d)}>
                      Suppr.
                    </button>
                  </>
                )}
              </div>
            </li>
          ))}
        </ul>
      ) : (
        <p className="muted small">Aucun devis ni contrat pour ce concert.</p>
      )}
      {msg && (
        <p className="warn" role="alert">
          {msg}
        </p>
      )}

      {canEdit && (
      <div className="row" style={{ gap: '0.5rem', flexWrap: 'wrap' }}>
        <button className="btn" onClick={() => setGenKind('devis')}>
          + Devis
        </button>
        <button className="btn primary" onClick={() => setGenKind('contrat')}>
          + Contrat
        </button>
      </div>
      )}

      {(hasContract || concert.contract_signed_at) && (
        <label className="row" style={{ gap: '0.4rem', flexWrap: 'wrap', marginTop: '0.4rem' }}>
          <input
            type="checkbox"
            checked={!!concert.contract_signed_at}
            disabled={!canEdit}
            onChange={(e) => onPatch({ contract_signed_at: e.target.checked ? todayISO() : null })}
          />
          {concert.contract_signed_at ? (
            <>
              <span className="ok-text">Contrat signé reçu le</span>
              <input
                type="date"
                value={concert.contract_signed_at}
                readOnly={!canEdit}
                onChange={(e) => e.target.value && onPatch({ contract_signed_at: e.target.value })}
                style={{ width: 'auto' }}
              />
            </>
          ) : (
            <span>
              Contrat signé reçu
              {contractSent && <span className="muted small"> (en attente du retour signé)</span>}
            </span>
          )}
        </label>
      )}

      {genKind && (
        <GenerateModal
          concert={concert}
          initialKind={genKind}
          onClose={() => setGenKind(null)}
          onCreated={reload}
        />
      )}
      {sendTarget && (
        <SendModal
          doc={sendTarget}
          concert={concert}
          groupName={groupName}
          onClose={() => setSendTarget(null)}
          onSent={() => {
            setSendTarget(null);
            void reload();
          }}
        />
      )}
    </div>
  );
}

type Choice = 'devis' | ContractType;

function GenerateModal({
  concert,
  initialKind,
  onClose,
  onCreated,
}: {
  concert: ConcertDetail;
  initialKind: DocKind;
  onClose: () => void;
  onCreated: () => Promise<void> | void;
}) {
  const { settings } = useDocSettings();
  const [choice, setChoice] = useState<Choice>(initialKind === 'devis' ? 'devis' : 'petit');
  const [amount, setAmount] = useState(String(parseAmount(concert.fee) || ''));
  const [surFacture, setSurFacture] = useState(!concert.fee_guso);
  const [preview, setPreview] = useState<DocPreview | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<{ name: string; gdoc_url: string; warnings: string[] } | null>(null);

  const req = {
    kind: (choice === 'devis' ? 'devis' : 'contrat') as DocKind,
    contract_type: choice === 'devis' ? undefined : choice,
    amount: amount.trim(),
    sur_facture: choice === 'devis' && surFacture,
  };

  useEffect(() => {
    let live = true;
    const t = setTimeout(() => {
      previewDocument(concert.id, req)
        .then((p) => live && setPreview(p))
        .catch(() => live && setPreview(null));
    }, 250);
    return () => {
      live = false;
      clearTimeout(t);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [concert.id, choice, amount, surFacture]);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      const r = await createDocument(concert.id, req);
      setDone(r);
      await onCreated();
    } catch (e) {
      setError(errText(e, 'Échec de la génération.'));
    } finally {
      setBusy(false);
    }
  }

  const v = preview?.vars ?? {};
  const f = preview?.flags ?? {};
  const tplSet =
    settings &&
    settings.folder_url &&
    (choice === 'devis' ? settings.tpl_devis_url : settings[`tpl_${choice}_url` as const]);

  return (
    <div className="modal-backdrop" onClick={onClose}>
      <div className="modal stack" onClick={(e) => e.stopPropagation()}>
        <div className="row between full">
          <h3>{done ? 'Document créé' : 'Générer un devis ou un contrat'}</h3>
          <button className="btn small" aria-label="Fermer" onClick={onClose}>
            ✕
          </button>
        </div>

        {done ? (
          <>
            <p>
              <strong>{done.name}</strong> est dans le dossier Contrats du Drive.
            </p>
            {done.warnings.length > 0 && (
              <ul className="warn small">
                {done.warnings.map((w) => (
                  <li key={w}>{w}</li>
                ))}
              </ul>
            )}
            <p className="muted small">Relis-le (et retouche-le si besoin) dans Google Docs avant de l'envoyer.</p>
            <div className="row" style={{ justifyContent: 'flex-end' }}>
              <a className="btn" href={done.gdoc_url} target="_blank" rel="noreferrer">
                ✎ Ouvrir le Google Doc
              </a>
              <button className="btn primary" onClick={onClose}>
                OK
              </button>
            </div>
          </>
        ) : (
          <>
            <label className="field full">
              <span>Document</span>
              <select value={choice} onChange={(e) => setChoice(e.target.value as Choice)}>
                <option value="devis">Devis</option>
                {(Object.keys(CONTRACT_LABELS) as ContractType[]).map((k) => (
                  <option key={k} value={k}>
                    Contrat — {CONTRACT_LABELS[k].toLowerCase()}
                  </option>
                ))}
              </select>
            </label>
            <div className="grid2">
              <label className="field">
                <span>Cachet (€)</span>
                <input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
              </label>
              {choice === 'devis' && (
                <label className="row" style={{ gap: '0.35rem', alignSelf: 'end' }}>
                  <input type="checkbox" checked={surFacture} onChange={(e) => setSurFacture(e.target.checked)} />
                  « payée sur facture »
                </label>
              )}
            </div>

            {settings && !tplSet && (
              <p className="warn small">
                Modèle ou dossier non renseigné : <Link to="/settings">Réglages › Devis & contrats</Link>.
              </p>
            )}

            {preview && (
              <div className="doc-preview small">
                <ul className="list">
                  <li>
                    <span>Organisateur</span>
                    <span className="pre">{v['orga.bloc'] || '—'}</span>
                  </li>
                  {choice !== 'devis' && (
                    <li>
                      <span>Signataire</span>
                      <span>{v['orga.representant'] || '—'}</span>
                    </li>
                  )}
                  <li>
                    <span>Date · horaires</span>
                    <span>
                      {v['concert.date'] || '—'} · {v['concert.horaires']}
                    </span>
                  </li>
                  <li>
                    <span>Équipe</span>
                    <span>
                      {v['concert.equipe']} : {v['concert.equipe_detail']}
                    </span>
                  </li>
                  <li>
                    <span>Sono</span>
                    <span>{f.sono === 'organisateur' ? "fournie par l'organisateur" : 'Kenata'}{f.plein_air ? ' · plein air' : ''}</span>
                  </li>
                  <li>
                    <span>Cachet</span>
                    <span>
                      {v['cachet.montant'] ? `${v['cachet.montant']} € (${v['cachet.lettres']})` : '—'}
                    </span>
                  </li>
                  {v['guso.detail'] && (
                    <li>
                      <span>GUSO</span>
                      <span>{v['guso.detail']}</span>
                    </li>
                  )}
                  {f.hebergement && (
                    <li>
                      <span>Hébergement</span>
                      <span>{v['hebergement.detail']}</span>
                    </li>
                  )}
                </ul>
                {preview.warnings.length > 0 && (
                  <ul className="warn">
                    {preview.warnings.map((w) => (
                      <li key={w}>{w}</li>
                    ))}
                  </ul>
                )}
                <p className="muted">
                  Équipe, sono et plein air viennent des tags de la checklist matos ; infos manquantes : à compléter sur la
                  fiche, ou directement dans le Google Doc généré.
                </p>
              </div>
            )}

            {error && (
              <p className="error" role="alert">
                {error}
              </p>
            )}
            <div className="row" style={{ justifyContent: 'flex-end' }}>
              <button className="btn" onClick={onClose} disabled={busy}>
                Annuler
              </button>
              <button className="btn primary" onClick={submit} disabled={busy || !tplSet}>
                {busy ? 'Génération…' : 'Générer'}
              </button>
            </div>
          </>
        )}
      </div>
    </div>
  );
}

function SendModal({
  doc,
  concert,
  groupName,
  onClose,
  onSent,
}: {
  doc: ConcertDocument;
  concert: ConcertDetail;
  groupName: string;
  onClose: () => void;
  onSent: () => void;
}) {
  const { settings: billing } = useBilling();
  const isContract = doc.kind === 'contrat';
  const dateFr = frDate(concert.date);
  const venue = concert.venue_name ?? '';
  const what = isContract ? 'Contrat' : 'Devis';
  const signature = billing?.email_signature ?? '';

  const [to, setTo] = useState(doc.sent_to ?? concert.contacts?.org?.email ?? '');
  const [subject, setSubject] = useState(`${what} ${[groupName, venue, dateFr].filter(Boolean).join(' - ')}`);
  const [body, setBody] = useState('');
  const [rider, setRider] = useState(isContract);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // Corps par défaut, une fois la signature chargée.
  useEffect(() => {
    if (body) return;
    setBody(
      isContract
        ? `Bonjour,\n\nVous trouverez ci-joint le contrat pour le concert de ${groupName}${dateFr ? ' du ' + dateFr : ''}${venue ? ' (' + venue + ')' : ''}, ainsi que notre fiche technique et rider.\n\nMerci de nous le retourner signé, avec la mention « Lu et approuvé ». N'hésitez pas à nous contacter pour toute question.\n\n${signature}`
        : `Bonjour,\n\nComme convenu, vous trouverez ci-joint notre devis pour un concert de ${groupName}${dateFr ? ' le ' + dateFr : ''}${venue ? ' (' + venue + ')' : ''}.\n\nN'hésitez pas à nous contacter pour toute question.\n\n${signature}`
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [billing]);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await sendDocument(doc.id, { to: to.trim(), subject, body, attach_rider: rider });
      onSent();
    } catch (e) {
      setError(errText(e, "Échec de l'envoi."));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="modal-backdrop" onClick={onClose}>
      <div className="modal stack" onClick={(e) => e.stopPropagation()}>
        <div className="row between full">
          <h3>Envoyer : {docLabel(doc).toLowerCase()}</h3>
          <button className="btn small" aria-label="Fermer" onClick={onClose}>
            ✕
          </button>
        </div>
        {doc.sent_at && (
          <p className="muted small">
            Déjà envoyé le {frDate(doc.sent_at)} à {doc.sent_to}. Le PDF envoyé reprend la version actuelle du Google Doc.
          </p>
        )}
        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}
        <label className="field full">
          <span>Destinataire</span>
          <input type="email" value={to} onChange={(e) => setTo(e.target.value)} placeholder="organisateur@…" />
        </label>
        <label className="field full">
          <span>Objet</span>
          <input value={subject} onChange={(e) => setSubject(e.target.value)} />
        </label>
        <label className="field full">
          <span>Message</span>
          <textarea rows={10} value={body} onChange={(e) => setBody(e.target.value)} />
        </label>
        <label className="row" style={{ gap: '0.35rem' }}>
          <input type="checkbox" checked={rider} onChange={(e) => setRider(e.target.checked)} />
          Joindre la fiche technique / rider
        </label>
        <p className="muted small">
          📎 {doc.name}.pdf{rider ? ' + rider' : ''}. Une copie du PDF est rangée dans le dossier Contrats du Drive.
        </p>
        <div className="row" style={{ justifyContent: 'flex-end' }}>
          <button className="btn" onClick={onClose} disabled={busy}>
            Annuler
          </button>
          <button className="btn primary" onClick={submit} disabled={busy || !to.trim() || !subject.trim() || !body.trim()}>
            {busy ? 'Envoi…' : 'Envoyer'}
          </button>
        </div>
      </div>
    </div>
  );
}
