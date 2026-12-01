export type Role =
  | 'demandeur' | 'valideur' | 'agent_n1' | 'technicien_n2' | 'intervenant_n3'
  | 'astreinte' | 'responsable_systeme' | 'rssi' | 'dsi' | 'admin';

export interface User {
  id: number;
  name: string;
  username: string;
  email: string;
  phone?: string;
  job_title?: string;
  department?: { id: number; name: string; direction?: string; site?: string } | null;
  manager?: { id: number; name: string } | null;
  delegate?: { id: number; name: string } | null;
  is_local: boolean;
  roles: Role[];
  role_labels: string[];
  groups: { id: number; name: string; level: string }[];
  is_agent: boolean;
  on_call: { phone?: string; name?: string };
  announcements: { id: number; message: string; level: string; ticket_id?: number }[];
}

export interface Sla {
  state: 'ok' | 'risque' | 'depasse' | 'suspendu' | 'termine' | 'sans_delai' | 'validation';
  target?: string;
  due_at?: string;
  percent?: number;
  remaining_minutes?: number;
  met?: boolean | null;
}

export interface TicketSummary {
  id: number;
  number: string;
  title: string;
  type: 'incident' | 'demande' | null;
  status: string;
  status_label: string;
  priority: string | null;
  channel: string;
  level: string;
  registered_at: string;
  resolution_due_at?: string;
  requester: any;
  assignee: any;
  group: any;
  category: any;
  is_security: boolean;
  catalog?: string;
  sla: Sla;
}

export interface Page<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
  per_page: number;
}

export interface FormField {
  name: string;
  label: string;
  type: 'text' | 'textarea' | 'date' | 'select' | 'checkbox' | 'user' | 'software';
  options?: string[] | Record<string, string>;
  required?: boolean;
  agent_only?: boolean;
  show_if?: Record<string, string>;
}

export interface CatalogItem {
  id: number;
  code: string;
  name: string;
  examples?: string;
  description?: string;
  form_fields: FormField[] | null;
  approval: string;
  identity_check: boolean;
  ack_minutes: number;
  realization_minutes: number | null;
  category_id: number;
}

export interface Lookups {
  categories: { id: number; code: string; name: string; is_security: boolean }[];
  catalog: CatalogItem[];
  services: { id: number; name: string; critical: boolean; category_id: number }[];
  software: { id: number; name: string; version?: string }[];
  statuses: Record<string, string>;
  impacts: { code: string; label: string; help: string }[];
  gravities: { code: number; label: string; help: string }[];
  roles: Record<string, string>;
  groups?: { id: number; name: string; level: string; users: { id: number; name: string }[] }[];
  suppliers?: { id: number; name: string }[];
  reasons?: { id: number; type: string; label: string }[];
  matrix?: { impact: string; gravity: number; priority: string }[];
  matrix_reference?: string;
  agents?: { id: number; name: string }[];
}

export const APPROVAL_LABELS: Record<string, string> = {
  none: 'Aucune',
  manager: 'Chef de service',
  resource_owner: 'Propriétaire de la ressource',
  hierarchy: 'Hiérarchie',
  system_manager: 'Responsable Système',
  change_committee: 'Comité des changements',
  if_off_catalog: 'Si hors catalogue (hiérarchie)',
};

export const CHANNEL_LABELS: Record<string, string> = {
  portail: 'Portail', courriel: 'Courriel', telephone: 'Téléphone', visite: 'Visite', courrier: 'Courrier', supervision: 'Supervision',
};
