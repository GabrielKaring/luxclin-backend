<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Catálogo das permissões do sistema. O `value` é o nome persistido em `permissions.name` e usado no
 * middleware `permission:`.
 */
enum PermissionName: string
{
    case AppointmentsViewAll = 'appointments.view-all';
    case AppointmentsCreate = 'appointments.create';
    case AppointmentsEdit = 'appointments.edit';
    case AppointmentsCheckIn = 'appointments.check-in';
    case AppointmentsViewOwn = 'appointments.view-own';

    case MedicalRecordsView = 'medical-records.view';
    case MedicalRecordsCreate = 'medical-records.create';
    case MedicalRecordsUpdate = 'medical-records.update';
    case MedicalRecordsFullAccess = 'medical-records.full-access';

    case PatientsView = 'patients.view';
    case PatientsCreate = 'patients.create';
    case PatientsEdit = 'patients.edit';
    case PatientsDelete = 'patients.delete';
    case PatientsViewIdentity = 'patients.view-identity';
    case PatientsViewOwnPortal = 'patients.view-own-portal';

    case FinancialViewReports = 'financial.view-reports';
    case FinancialViewOwnCommissions = 'financial.view-own-commissions';

    case DashboardView = 'dashboard.view';
    case AnalyticsView = 'analytics.view';
    case PrivacyManage = 'privacy.manage';
    case ResourcesManage = 'resources.manage';

    case SettingsManageServices = 'settings.manage-services';
    case SettingsViewClinic = 'settings.view-clinic';
    case SettingsManageClinic = 'settings.manage-clinic';
    case SettingsManageTeam = 'settings.manage-team';

    case UsersView = 'users.view';
    case UsersManage = 'users.manage';

    case ProfessionalsView = 'professionals.view';
    case ProfessionalsManage = 'professionals.manage';

    /**
     * @return list<self>
     */
    public static function matrix(): array
    {
        return array_values(array_filter(self::cases(), fn (self $permission): bool => $permission->inMatrix()));
    }

    /**
     * Permissão da equipe da clínica, distribuída entre os papéis pela matriz. A do portal é do paciente
     * e fica com o papel `client`.
     */
    public function inMatrix(): bool
    {
        return match ($this) {
            self::PatientsViewOwnPortal => false,
            self::AppointmentsViewAll,
            self::AppointmentsCreate,
            self::AppointmentsEdit,
            self::AppointmentsCheckIn,
            self::AppointmentsViewOwn,
            self::MedicalRecordsView,
            self::MedicalRecordsCreate,
            self::MedicalRecordsUpdate,
            self::MedicalRecordsFullAccess,
            self::PatientsView,
            self::PatientsCreate,
            self::PatientsEdit,
            self::PatientsDelete,
            self::PatientsViewIdentity,
            self::FinancialViewReports,
            self::FinancialViewOwnCommissions,
            self::DashboardView,
            self::AnalyticsView,
            self::PrivacyManage,
            self::ResourcesManage,
            self::SettingsManageServices,
            self::SettingsViewClinic,
            self::SettingsManageClinic,
            self::SettingsManageTeam,
            self::UsersView,
            self::UsersManage,
            self::ProfessionalsView,
            self::ProfessionalsManage => true,
        };
    }
}
