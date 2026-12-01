import type { GuideModule } from "@/lib/guides/types";

export const usersGroupsGuide: GuideModule = {
  slug: "users-groups",
  title: "Utilisateurs, départements et groupes",
  summary:
    "Construisez l'audience utilisateurs avec CRUD, un assistant de mapping CSV, des départements, des groupes et des scores de risque.",
  keywords: [
    "utilisateurs",
    "cibles",
    "départements",
    "groupes",
    "csv",
    "audience",
    "risque",
  ],
  openInAppHref: "/org/users",
  overview:
    "Les utilisateurs sont l'audience de formation et de checklists et sont associés à des comptes de connexion (généralement le rôle learner)—ce ne sont pas des opérateurs de l'organisation. Gérez les utilisateurs sur la page Utilisateurs (CRUD et assistant CSV), ouvrez un profil utilisateur pour voir les checklists connectées, maintenez les départements comme liste gérée pour les formulaires, puis organisez-les en groupes avec un sélecteur de membres afin que les campagnes puissent cibler des départements entiers. Archivez un groupe en soft-delete via status=inactive. Les packs de checklists publiés avec auto-assignation créent des instances lors de l'ajout d'un nouvel utilisateur.",
  example: {
    title: "Import CSV Finance avant le Q4",
    narrative:
      "Priya ouvre Importer les utilisateurs, téléverse finance-q4.csv (186 lignes), mappe Email Address → email et enregistre un modèle RH, prévisualise les comptages créer/mettre à jour, valide l'import, puis confirme que les checklists Welcome Pack ont été auto-assignées sur le profil d'une nouvelle embauche.",
  },
  steps: [
    {
      title: "Ouvrez Utilisateurs",
      body: "Importez les utilisateurs et consultez les scores de risque depuis l'espace Utilisateurs.",
      href: "/org/users",
    },
    {
      title: "Gérez les départements",
      body: "Créez et maintenez les départements sur la page Départements, puis sélectionnez-les lors de l'ajout ou de l'import d'utilisateurs.",
      href: "/org/departments",
    },
    {
      title: "Créez ou importez des utilisateurs",
      body: "Ajoutez ou modifiez une personne avec le formulaire utilisateur (titre, manager, date d'embauche, téléphone, lieu, type d'emploi, langue, fuseau horaire, risque). Utilisez Importer les utilisateurs pour un assistant : téléversez n'importe quel CSV entreprise, mappez les colonnes aux champs plateforme (e-mail requis), enregistrez éventuellement un modèle de mapping par tenant, prévisualisez les erreurs de ligne, puis validez. Les packs d'auto-assignation attachent les checklists d'onboarding et préremplissent rôle/début/manager depuis le profil.",
    },
    {
      title: "Ouvrez un profil utilisateur",
      body: "Utilisez Ouvrir sur une ligne pour consulter les checklists connectées et connecter un modèle ou un pack depuis le profil.",
    },
    {
      title: "Ouvrez Groupes",
      body: "Créez des groupes d'audience séparément de la liste des utilisateurs.",
      href: "/org/groups",
    },
    {
      title: "Choisissez les membres dans la modale du groupe",
      body: "Nommez le groupe et sélectionnez les utilisateurs avec le sélecteur de membres afin que les campagnes ciblent des départements entiers.",
    },
  ],
  diagram: {
    title: "Flux de préparation de l'audience",
    nodes: [
      { id: "csv", label: "CSV / CRUD" },
      { id: "depts", label: "Départements" },
      { id: "groups", label: "Groupes" },
      { id: "risk", label: "Scores de risque" },
      { id: "ready", label: "Prêt pour campagne" },
    ],
    edges: [
      { from: "csv", to: "depts" },
      { from: "depts", to: "groups" },
      { from: "groups", to: "risk" },
      { from: "risk", to: "ready" },
    ],
  },
  mock: {
    chromeTitle: "Acme · Utilisateurs",
    stats: [
      { label: "Utilisateurs", value: "186" },
      { label: "Départements", value: "6" },
      { label: "Groupes", value: "8" },
      { label: "Risque élevé", value: "2" },
    ],
    highlight: {
      title: "Département Finance",
      caption: "Import CSV réussi · 186 utilisateurs prêts",
      progress: 100,
    },
    rows: [
      { title: "alex.ng@acme.test", meta: "Finance · Risque élevé" },
      { title: "maya.cole@acme.test", meta: "Finance · Risque moyen" },
      { title: "ops-all", meta: "Groupe · 64 membres" },
    ],
    annotations: [
      {
        label: "CSV",
        note: "L'assistant mappe les colonnes, simule les erreurs de ligne, fait un upsert par e-mail et crée les départements par nom si besoin.",
      },
      {
        label: "Groupes",
        note: "Utilisez le sélecteur de membres pour que les campagnes ciblent des départements entiers.",
      },
    ],
  },
  related: ["training", "checklists", "getting-started"],
};
