<?php

declare(strict_types=1);

namespace App\Enums;

enum PermissionModule: string
{
    case Appointments = 'appointments';
    case MedicalRecords = 'medical-records';
    case Patients = 'patients';
    case Financial = 'financial';
    case Dashboard = 'dashboard';
    case Analytics = 'analytics';
    case Privacy = 'privacy';
    case Resources = 'resources';
    case Settings = 'settings';
    case Users = 'users';
    case Professionals = 'professionals';
    case Billing = 'billing';

    public function label(): string
    {
        return match ($this) {
            self::Appointments => 'Agenda',
            self::MedicalRecords => 'Prontuário',
            self::Patients => 'Pacientes',
            self::Financial => 'Financeiro',
            self::Dashboard => 'Painel',
            self::Analytics => 'Análises',
            self::Privacy => 'Privacidade',
            self::Resources => 'Recursos físicos',
            self::Settings => 'Configurações',
            self::Users => 'Usuários',
            self::Professionals => 'Profissionais',
            self::Billing => 'Assinatura',
        };
    }

    public static function matrix(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $module): bool => $module->matrixPermissions() !== [],
        ));
    }

    /**
     * @return list<PermissionName>
     */
    public function matrixPermissions(): array
    {
        return array_values(array_filter(
            PermissionName::matrix(),
            fn (PermissionName $permission): bool => $permission->module() === $this,
        ));
    }
}
