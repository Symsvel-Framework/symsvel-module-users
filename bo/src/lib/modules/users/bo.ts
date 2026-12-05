import { generatedTranslation } from '../../i18n/generated-translations';

export type BoUser = {
  id: number;
  email: string;
  language: string | null;
  enabled: boolean;
  email_verified: boolean;
  invitation_pending?: boolean;
  created_at: string;
  anonymized_at?: string | null;
};
export type BoUsersResponse = { data: BoUser[] };

const messages = {
  fr: {
    title: 'Utilisateurs', heading: 'Gestion des utilisateurs',
    intro: 'Les comptes créés depuis le BO reçoivent un lien pour choisir leur mot de passe.',
    email: 'Adresse e-mail', accountLanguage: 'Langue du compte', inviteIntro: 'Le destinataire choisira son mot de passe et activera son compte depuis le lien reçu par e-mail.',
    create: 'Inviter un utilisateur', creating: 'Invitation…', list: 'Comptes utilisateurs',
    refresh: 'Actualiser', loading: 'Chargement…', none: 'Aucun utilisateur.',
    enabled: 'Actif', disabled: 'Désactivé', anonymized: 'Neutralisé', verified: 'Vérifié', unverified: 'Non vérifié',
    state: 'État', emailState: 'Adresse', createdAt: 'Créé le', actions: 'Actions',
    search: 'Rechercher', searchHint: 'Adresse e-mail…', resend: 'Renvoyer l’invitation',
    resent: 'Nouvelle invitation envoyée.', resendVerification: 'Renvoyer la confirmation d’adresse', verificationResent: 'Nouvelle confirmation d’adresse envoyée.', edit: 'Modifier',
    save: 'Enregistrer', saving: 'Enregistrement…', cancel: 'Annuler', delete: 'Supprimer',
    confirmDelete: 'Supprimer définitivement cet utilisateur ?',
    created: 'Utilisateur invité.', updated: 'Utilisateur modifié.', deleted: 'Utilisateur supprimé.',
    mailPending: 'E-mail non délivré. Le lien peut être renvoyé depuis la liste.',
    forbidden: 'Action non autorisée.', conflict: 'Adresse déjà utilisée.', invalid: 'Saisie invalide.',
    session: 'Session expirée. Reconnectez-vous.', failure: 'Opération impossible.',
    avatarTitle: "Photo de profil",
    avatarHelp: "JPEG, PNG ou WebP, 2 Mo maximum. La photo est privée.",
    avatarEmpty: "Aucune photo de profil.",
    avatarRemove: "Supprimer la photo",
    avatarConfirmRemove: "Supprimer la photo de cet utilisateur ?",
    avatarRemoved: "Photo supprimée.",
    avatarDisabled: "Le compte doit être actif pour ajouter une photo.",
    avatarConflict: "Une opération sur la photo est déjà en cours. Actualisez avant de réessayer.",
    avatarTooLarge: "La photo dépasse 2 Mo.",
    avatarInvalid: "Image invalide. Choisissez un JPEG, PNG ou WebP.",
    avatarFailure: "Impossible de traiter la photo."
  },
  en: {
    title: 'Users', heading: 'Manage users',
    intro: 'Accounts created in BO receive a link to choose their own password.',
    email: 'Email address', accountLanguage: 'Account language', inviteIntro: 'The recipient will choose their password and activate their account using the emailed link.',
    create: 'Invite user', creating: 'Inviting…', list: 'User accounts',
    refresh: 'Refresh', loading: 'Loading…', none: 'No users.',
    enabled: 'Active', disabled: 'Disabled', anonymized: 'De-identified', verified: 'Verified', unverified: 'Unverified',
    state: 'Status', emailState: 'Email', createdAt: 'Created', actions: 'Actions',
    search: 'Search', searchHint: 'Email address…', resend: 'Resend invitation',
    resent: 'New invitation sent.', resendVerification: 'Resend email confirmation', verificationResent: 'New email confirmation sent.', edit: 'Edit',
    save: 'Save', saving: 'Saving…', cancel: 'Cancel', delete: 'Delete',
    confirmDelete: 'Permanently delete this user?',
    created: 'User invited.', updated: 'User updated.', deleted: 'User deleted.',
    mailPending: 'Email not delivered. You can resend the link from the list.',
    forbidden: 'Permission denied.', conflict: 'Email already in use.', invalid: 'Invalid input.',
    session: 'Session expired. Please sign in.', failure: 'Operation failed.',
    avatarTitle: "Profile photo",
    avatarHelp: "JPEG, PNG or WebP, maximum 2 MB. The photo is private.",
    avatarEmpty: "No profile photo.",
    avatarRemove: "Remove photo",
    avatarConfirmRemove: "Remove this user's photo?",
    avatarRemoved: "Photo removed.",
    avatarDisabled: "The account must be active to add a photo.",
    avatarConflict: "A photo operation is already in progress. Refresh before trying again.",
    avatarTooLarge: "The photo exceeds 2 MB.",
    avatarInvalid: "Invalid image. Choose a JPEG, PNG or WebP.",
    avatarFailure: "Unable to process the photo."
  }
};
export function isNeutralized(user: BoUser): boolean { return typeof user.anonymized_at === 'string' && user.anonymized_at.length > 0; }
export type BoUsersCopy = (typeof messages)['fr'];
export function boUsersCopy(language: string | null): BoUsersCopy {
  const base = language?.trim().toLowerCase().replace(/_/g, '-').split('-')[0] === 'fr' ? messages.fr : messages.en;
  return Object.fromEntries(Object.entries(base).map(([key, value]) => [
    key, generatedTranslation(language, 'bo.users.' + key) ?? value
  ])) as BoUsersCopy;
}
