export interface PatientRecord {
    id: string;
    name: string;
    phone: string;
    email?: string | null;
    tax_id?: string | null;
    whatsapp_verified: boolean;
    created_at: string;
}

export type AppointmentStatus =
    | 'SCHEDULED'
    | 'CONFIRMED'
    | 'ARRIVED'
    | 'IN_CONSULTATION'
    | 'COMPLETED'
    | 'CANCELLED'
    | 'NO_SHOW';

export const APPOINTMENT_STATUS_LABELS: Record<AppointmentStatus, string> = {
    SCHEDULED: 'Agendado',
    CONFIRMED: 'Confirmado',
    ARRIVED: 'Chegou',
    IN_CONSULTATION: 'Em consulta',
    COMPLETED: 'Concluído',
    CANCELLED: 'Cancelado',
    NO_SHOW: 'Não compareceu',
};

export interface AppointmentRecord {
    id: string;
    patient_name: string;
    professional_name: string;
    room_name: string;
    scheduled_at: string;
    status: AppointmentStatus;
    billing_type: 'Private' | 'Insurance' | 'Package';
}

export interface MedicalRecordItem {
    id: string;
    patient_name: string;
    author_name: string;
    title: string;
    visibility: 'PRIVATE' | 'SHARED_TEAM' | 'PUBLIC_CLINIC';
    created_at: string;
}

export type WaitlistShift = 'MORNING' | 'AFTERNOON' | 'ANY';

export const WAITLIST_SHIFT_LABELS: Record<WaitlistShift, string> = {
    MORNING: 'Manhã',
    AFTERNOON: 'Tarde',
    ANY: 'Qualquer',
};

export type WaitlistStatus = 'WAITING' | 'NOTIFIED' | 'BOOKED';

export const WAITLIST_STATUS_LABELS: Record<WaitlistStatus, string> = {
    WAITING: 'Aguardando',
    NOTIFIED: 'Notificado',
    BOOKED: 'Agendado',
};

export interface WaitlistItem {
    id: string;
    patient_name: string;
    phone: string;
    preferred_shift: WaitlistShift;
    specialty: string;
    status: WaitlistStatus;
    created_at: string;
}

export interface ClinicUserRecord {
    id: number;
    name: string;
    email: string;
    tenant_id: string | null;
    is_active: boolean;
    created_at?: string | null;
    email_verified_at?: string | null;
    roles: string[];
    role_permissions: string[];
    extra_permissions: string[];
    all_permissions: string[];
    professional?: {
        id: string;
        name: string;
        specialty: string;
        license_number: string;
        is_active: boolean;
    } | null;
}

export interface WhatsAppInstanceSummary {
    id: string;
    label: string;
    phone_number: string;
    instance_name: string;
    category: string;
    is_default: boolean;
    active: boolean;
    attendant_name?: string | null;
}
