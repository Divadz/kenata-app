// Modèles du socle (Lot 0). Les entités métier (Song, Setlist, Concert,
// BookingCard...) seront ajoutées avec leurs lots respectifs.

export type Role = 'owner' | 'admin' | 'member';

export interface MemberProfile {
  name?: string;
  instrument?: string;
  nickname?: string;
}

export interface Member {
  user_id?: string;
  role: Role;
  email: string;
  profile?: MemberProfile;
}

export interface Invitation {
  email: string;
  role: Exclude<Role, 'owner'>;
  invitedBy?: string;
  createdAt?: number;
}

export interface GroupMeta {
  name: string;
  default_tuning?: string;
  logo?: string;
  color_primary?: string;
  onboarding_pct?: number;
}

// --- Lot 1 : Répertoire ---

export type SongType = 'reprise' | 'compo';

export interface Song {
  title: string;
  artist?: string;
  album?: string;
  duration_sec?: number;
  type: SongType;
  mastery: number; // 0..5
  tuning?: string;
  music_key?: string;
  bpm?: number;
  cover?: string;
  // Fiche morceau (intégrée en colonnes côté MySQL)
  roles?: string;
  watch?: string;
}

// --- Lot 2 : Setlists ---

export type SetlistItemType = 'song' | 'free' | 'souffleur';

export interface SetlistItem {
  type: SetlistItemType;
  song_id?: string | null;
  label?: string | null;
  est_duration_sec?: number | null;
  souffleur_text?: string | null;
  souffleur_mood?: string | null;
  // Données morceau enrichies (renvoyées par le serveur, lecture seule).
  song_title?: string | null;
  song_artist?: string | null;
  song_duration?: number | null;
  song_tuning?: string | null;
  song_key?: string | null;
  song_bpm?: number | null;
}

export interface SetlistSummary {
  id: string;
  name: string;
  target_duration_min: number | null;
  share_token: string | null;
  item_count: number;
  total_sec: number;
}

export interface SetlistDetail {
  id: string;
  name: string;
  target_duration_min: number | null;
  share_token: string | null;
  items: SetlistItem[];
}

// --- Lot 3 : Concerts & Matos ---

/** Fiche du répertoire de contacts (source de vérité unique). */
export interface Contact {
  id: string;
  name: string;
  phone: string | null;
  email: string | null;
  notes?: string | null;
}

export interface ContactInfo {
  /** Référence vers la fiche du répertoire. */
  contact_id?: string;
  name?: string;
  phone?: string;
  email?: string;
}
export interface ConcertContacts {
  org?: ContactInfo;
  sound?: ContactInfo;
  light?: ContactInfo;
  /** Adresse à faire figurer sur le contrat (multiligne). */
  contract_address?: string;
}
export interface TicketLink {
  label?: string;
  url?: string;
}
export interface RoadmapItem {
  time?: string;
  label?: string;
}
/** Élément d'inventaire matos, coché par défaut ou non. */
export interface GearItem {
  id: string;
  label: string;
  default_checked: boolean;
}

export interface ConcertSummary {
  id: string;
  date: string | null;
  start_time?: string | null;
  arrival_time?: string | null;
  venue_name: string | null;
  visibility: 'public' | 'private';
  /** Date en option (pas encore confirmée) vs validée. */
  is_option?: boolean;
  merch?: boolean;
  /** Concert passé réglé (cachet perçu). */
  paid?: boolean;
  /** Date du paiement (YYYY-MM-DD), renseignée au marquage « payé ». */
  paid_date?: string | null;
  /** Une facture a été envoyée par mail pour ce concert. */
  invoice_sent?: boolean;
  fee?: string | null;
  fee_guso?: boolean;
  target_duration_min: number | null;
  setlist_id: string | null;
  setlist_name?: string | null;
  setlist_sec?: string | number | null;
  /** Fournis par la liste pour la home (navigation + contacts) et la recherche. */
  address?: string | null;
  contacts?: ConcertContacts | null;
  notes?: string | null;
}

export interface ConcertDetail extends ConcertSummary {
  start_time: string | null;
  arrival_time: string | null;
  poster_url: string | null;
  poster_is_link: boolean;
  on_site: boolean;
  tech_sheet_url: string | null;
  address: string | null;
  maps_url: string | null;
  parking: string | null;
  greenroom: string | null;
  catering: string | null;
  fee: string | null;
  fee_guso: boolean;
  lodging: string | null;
  merch: boolean;
  notes: string | null;
  contacts: ConcertContacts | null;
  ticket_links: TicketLink[] | null;
  roadmap: RoadmapItem[] | null;
  /** Ids des éléments matos cochés pour ce concert (figés à la création depuis les défauts). */
  gear_checklist: string[] | null;
  /** Signataire côté organisateur (contrat) ; à défaut, le nom du contact organisateur. */
  contract_signer?: string | null;
  /** Nombre / format des sets, si précisé au contrat (« 2 sets de 1h »). */
  sets_info?: string | null;
  /** Montant GUSO du sonorisateur, s'il diffère d'une part égale. */
  guso_sound_fee?: number | null;
  /** Date de réception du contrat signé (YYYY-MM-DD). */
  contract_signed_at?: string | null;
}

// --- Facturation (association) ---

export interface BillingSettings {
  name?: string;
  address_footer?: string;
  phone?: string;
  email?: string;
  website?: string;
  siret?: string;
  naf?: string;
  legal_form?: string;
  tva_mention?: string;
  payment_terms?: string;
  email_signature?: string;
  bank_name?: string;
  account_holder?: string;
  iban?: string;
  bic?: string;
  prefix?: string;
  /** Compteur : la prochaine facture sera next_year-next_seq (éditable). */
  next_year?: number;
  next_seq?: number;
}

export interface Invoice {
  id: string;
  number: string;
  year: number;
  seq: number;
  concert_id: string | null;
  issue_date: string;
  due_date: string | null;
  service_date: string | null;
  client_block: string | null;
  object_label: string | null;
  designation: string | null;
  qty: number;
  unit_price: number;
  amount: number;
  currency: string;
  notes: string | null;
  /** Jeton de lien public (null si révoqué). */
  share_token: string | null;
  /** Facture importée (PDF de l'ancien système) plutôt que générée. */
  imported: boolean;
  created_at: string;
}

// --- Lot 4 : Booking / CRM de démarchage ---

export type BookingStage =
  | 'a_contacter'
  | 'contacte'
  | 'relance'
  | 'en_discussion'
  | 'confirme'
  | 'refuse';

export type ExchangeType = 'appel' | 'mail' | 'sms' | 'autre';

export interface BookingExchange {
  date: string;
  type: ExchangeType;
  text: string;
}

export interface BookingLead {
  id: string;
  name: string;
  stage: BookingStage;
  position: number;
  city: string | null;
  type: string | null;
  contact_name: string | null;
  link: string | null;
  email: string | null;
  phone: string | null;
  est_fee: string | null;
  capacity: number | null;
  source: string | null;
  next_relance_date: string | null;
  next_relance_note: string | null;
  notes: string | null;
  exchanges: BookingExchange[];
  concert_id: string | null;
  /** Référence vers la fiche du répertoire (source de vérité du contact). */
  contact_id: string | null;
}

// --- Propositions de morceaux ---

export type ProposalStatus = 'open' | 'added' | 'dismissed';
export type ProposalVote = 'pour' | 'bof' | 'contre';

export interface ProposalVoteEntry {
  user_id: string;
  name: string;
  vote: ProposalVote;
}

export interface ProposalComment {
  id: string;
  user_id: string | null;
  name: string;
  body: string;
  created_at: string;
}

export interface SongProposal {
  id: string;
  title: string;
  artist: string | null;
  album: string | null;
  duration_sec: number | null;
  music_key: string | null;
  bpm: number | null;
  cover: string | null;
  listen_url: string | null;
  pitch: string | null;
  status: ProposalStatus;
  song_id: string | null;
  proposed_by: string | null;
  proposed_by_name: string | null;
  decided_by_name: string | null;
  decided_at: string | null;
  created_at: string;
  votes: ProposalVoteEntry[];
  comment_count: number;
  /** Présent uniquement sur GET /proposals/:id. */
  comments?: ProposalComment[];
}

// --- Devis & contrats (Google Docs) ---

export type DocKind = 'devis' | 'contrat';
export type ContractType = 'prive' | 'petit' | 'grand';

export interface DocSettings {
  folder_url?: string;
  tpl_devis_url?: string;
  tpl_prive_url?: string;
  tpl_petit_url?: string;
  tpl_grand_url?: string;
  rider_url?: string;
  rider_version?: string;
  representative?: string;
  representative_title?: string;
  sign_city?: string;
  court?: string;
  listen_url?: string;
  /** Modèles de mail (vides : texte par défaut). Variables {groupe} {date} {lieu} {document} {signature}. */
  mail_devis_subject?: string;
  mail_devis_body?: string;
  mail_contrat_subject?: string;
  mail_contrat_body?: string;
  tags_sono_orga?: string[];
  tags_sound_engineer?: string[];
  tags_outdoor?: string[];
  /** Lecture seule : accès Drive configuré côté serveur. */
  drive_configured?: boolean;
}

export interface ConcertDocument {
  id: string;
  concert_id: string;
  kind: DocKind;
  contract_type: ContractType | null;
  name: string;
  gdoc_url: string;
  amount: number | null;
  sent_at: string | null;
  sent_to: string | null;
  created_at: string;
}

export interface DocPreview {
  vars: Record<string, string>;
  flags: Record<string, string | boolean>;
  warnings: string[];
}
