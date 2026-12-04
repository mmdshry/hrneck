import {
  AppWindow,
  BarChart3,
  ClipboardList,
  ContactRound,
  Download,
  Eye,
  FileText,
  GraduationCap,
  History,
  KeyRound,
  Layers,
  Megaphone,
  MousePointerClick,
  Pencil,
  PenLine,
  Send,
  Settings2,
  Shield,
  Ticket,
  UsersRound,
  type LucideIcon,
} from "lucide-react";
import { PERMISSION_LABEL_STEMS, type OrgPermissionId } from "./permission-labels";

export type PermissionIcons = {
  module: LucideIcon;
  action: LucideIcon;
};

/**
 * Sidebar module icon plus a smaller action icon for each catalog permission.
 * Ticketing reports use a chart instead of an eye so they do not match "view all tickets".
 */
export const PERMISSION_ICONS = {
  "org.users.view": { module: ContactRound, action: Eye },
  "org.users.manage": { module: ContactRound, action: Pencil },
  "org.roles.manage": { module: KeyRound, action: Pencil },
  "org.departments.view": { module: Layers, action: Eye },
  "org.departments.manage": { module: Layers, action: Pencil },
  "org.groups.view": { module: UsersRound, action: Eye },
  "org.groups.manage": { module: UsersRound, action: Pencil },
  "org.campaigns.view": { module: Send, action: Eye },
  "org.campaigns.manage": { module: Send, action: Pencil },
  "org.training.view": { module: GraduationCap, action: Eye },
  "org.training.manage": { module: GraduationCap, action: Pencil },
  "org.checklists.view": { module: ClipboardList, action: Eye },
  "org.checklists.fill": { module: ClipboardList, action: PenLine },
  "org.checklists.manage": { module: ClipboardList, action: Pencil },
  "org.ticketing.tickets": { module: Ticket, action: MousePointerClick },
  "org.ticketing.view_all": { module: Ticket, action: Eye },
  "org.ticketing.admin": { module: Ticket, action: Shield },
  "org.kb.view": { module: FileText, action: Eye },
  "org.kb.manage": { module: FileText, action: Pencil },
  "org.ticketing.reports": { module: Ticket, action: BarChart3 },
  "org.ticketing.portal": { module: AppWindow, action: MousePointerClick },
  "org.reports.view": { module: BarChart3, action: Eye },
  "org.reports.export": { module: BarChart3, action: Download },
  "org.settings.view": { module: Settings2, action: Eye },
  "org.settings.manage": { module: Settings2, action: Pencil },
  "org.audit.view": { module: History, action: Eye },
  "org.announcements.manage": { module: Megaphone, action: Pencil },
} satisfies Record<keyof typeof PERMISSION_LABEL_STEMS, PermissionIcons>;

/** Icons for a catalog permission, or null when the key is unknown. */
export function permissionIcons(permission: string): PermissionIcons | null {
  if (!Object.hasOwn(PERMISSION_ICONS, permission)) {
    return null;
  }
  return PERMISSION_ICONS[permission as OrgPermissionId];
}
