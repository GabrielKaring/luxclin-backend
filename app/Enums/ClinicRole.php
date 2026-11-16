<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Papéis da equipe que cada clínica tem para si (`roles.clinic_id` = clínica). O `value` é o nome
 * persistido em `roles.name`.
 */
enum ClinicRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Professional = 'professional';
    case Receptionist = 'receptionist';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Proprietário',
            self::Admin => 'Administrador',
            self::Professional => 'Profissional',
            self::Receptionist => 'Recepcionista',
        };
    }

    /**
     * Quem passa de admin para este papel continua administrando a clínica; o owner tem a matriz inteira.
     */
    public function keepsClinicAdministration(): bool
    {
        return match ($this) {
            self::Owner, self::Admin => true,
            self::Professional, self::Receptionist => false,
        };
    }

    /**
     * O owner é o dono da clínica: fica com a matriz inteira e ninguém a edita.
     */
    public function isEditable(): bool
    {
        return match ($this) {
            self::Owner => false,
            self::Admin, self::Professional, self::Receptionist => true,
        };
    }

    /**
     * @return list<PermissionName>
     */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::Owner => [...PermissionName::matrix(), PermissionName::BillingManage],
            self::Admin => array_values(array_filter(
                PermissionName::matrix(),
                fn (PermissionName $permission): bool => $permission !== PermissionName::AppointmentsViewOwn,
            )),
            self::Professional => [
                PermissionName::AppointmentsCheckIn,
                PermissionName::AppointmentsViewOwn,
                PermissionName::MedicalRecordsView,
                PermissionName::MedicalRecordsCreate,
                PermissionName::MedicalRecordsUpdate,
                PermissionName::FinancialViewOwnCommissions,
                PermissionName::SettingsViewClinic,
            ],
            self::Receptionist => [
                PermissionName::AppointmentsViewAll,
                PermissionName::AppointmentsCreate,
                PermissionName::AppointmentsEdit,
                PermissionName::AppointmentsCheckIn,
                PermissionName::PatientsView,
                PermissionName::PatientsCreate,
                PermissionName::PatientsEdit,
                PermissionName::PatientsViewIdentity,
                PermissionName::DashboardView,
                PermissionName::SettingsViewClinic,
                PermissionName::ProfessionalsView,
            ],
        };
    }
}
