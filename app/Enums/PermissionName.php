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
    case PatientsExport = 'patients.export';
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

    case BillingManage = 'billing.manage';

    /**
     * @return list<self>
     */
    public static function matrix(): array
    {
        return array_values(array_filter(self::cases(), fn (self $permission): bool => $permission->inMatrix()));
    }

    public function module(): PermissionModule
    {
        return match ($this) {
            self::AppointmentsViewAll,
            self::AppointmentsCreate,
            self::AppointmentsEdit,
            self::AppointmentsCheckIn,
            self::AppointmentsViewOwn => PermissionModule::Appointments,
            self::MedicalRecordsView,
            self::MedicalRecordsCreate,
            self::MedicalRecordsUpdate,
            self::MedicalRecordsFullAccess => PermissionModule::MedicalRecords,
            self::PatientsView,
            self::PatientsCreate,
            self::PatientsEdit,
            self::PatientsDelete,
            self::PatientsViewIdentity,
            self::PatientsExport,
            self::PatientsViewOwnPortal => PermissionModule::Patients,
            self::FinancialViewReports,
            self::FinancialViewOwnCommissions => PermissionModule::Financial,
            self::DashboardView => PermissionModule::Dashboard,
            self::AnalyticsView => PermissionModule::Analytics,
            self::PrivacyManage => PermissionModule::Privacy,
            self::ResourcesManage => PermissionModule::Resources,
            self::SettingsManageServices,
            self::SettingsViewClinic,
            self::SettingsManageClinic,
            self::SettingsManageTeam => PermissionModule::Settings,
            self::UsersView,
            self::UsersManage => PermissionModule::Users,
            self::ProfessionalsView,
            self::ProfessionalsManage => PermissionModule::Professionals,
            self::BillingManage => PermissionModule::Billing,
        };
    }

    public function planModule(): ?PlanModule
    {
        return match ($this) {
            self::FinancialViewReports,
            self::FinancialViewOwnCommissions => PlanModule::Financial,
            self::AnalyticsView => PlanModule::PredictiveAnalytics,
            self::PatientsViewOwnPortal => PlanModule::ClientPortal,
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
            self::PatientsExport,
            self::DashboardView,
            self::PrivacyManage,
            self::ResourcesManage,
            self::SettingsManageServices,
            self::SettingsViewClinic,
            self::SettingsManageClinic,
            self::SettingsManageTeam,
            self::UsersView,
            self::UsersManage,
            self::ProfessionalsView,
            self::ProfessionalsManage,
            self::BillingManage => null,
        };
    }

    public function isCoveredBy(array $modules): bool
    {
        $module = $this->planModule();

        return $module === null || in_array($module, $modules, true);
    }

    public function label(): string
    {
        return match ($this) {
            self::AppointmentsViewAll => 'Ver a agenda da clínica',
            self::AppointmentsCreate => 'Criar agendamentos',
            self::AppointmentsEdit => 'Editar agendamentos',
            self::AppointmentsCheckIn => 'Fazer check-in',
            self::AppointmentsViewOwn => 'Ver a própria agenda',
            self::MedicalRecordsView => 'Ver prontuários',
            self::MedicalRecordsCreate => 'Criar registros no prontuário',
            self::MedicalRecordsUpdate => 'Editar registros no prontuário',
            self::MedicalRecordsFullAccess => 'Acessar e alterar o prontuário de qualquer profissional',
            self::PatientsView => 'Ver pacientes',
            self::PatientsCreate => 'Cadastrar pacientes',
            self::PatientsEdit => 'Editar pacientes',
            self::PatientsDelete => 'Excluir pacientes',
            self::PatientsViewIdentity => 'Ver CPF e data de nascimento completos',
            self::PatientsExport => 'Exportar pacientes',
            self::PatientsViewOwnPortal => 'Ver o próprio cadastro no portal',
            self::FinancialViewReports => 'Ver relatórios financeiros',
            self::FinancialViewOwnCommissions => 'Ver as próprias comissões',
            self::DashboardView => 'Ver o painel da clínica',
            self::AnalyticsView => 'Ver análises e recomendações',
            self::PrivacyManage => 'Gerenciar solicitações de privacidade',
            self::ResourcesManage => 'Gerenciar salas e equipamentos',
            self::SettingsManageServices => 'Gerenciar procedimentos',
            self::SettingsViewClinic => 'Ver a configuração da clínica',
            self::SettingsManageClinic => 'Alterar a configuração da clínica',
            self::SettingsManageTeam => 'Gerenciar as permissões da equipe',
            self::UsersView => 'Ver usuários',
            self::UsersManage => 'Cadastrar e editar usuários',
            self::ProfessionalsView => 'Ver profissionais',
            self::ProfessionalsManage => 'Gerenciar profissionais e ausências',
            self::BillingManage => 'Gerenciar a assinatura da clínica',
        };
    }

    /**
     * Permissão da equipe da clínica, distribuída entre os papéis pela matriz. A do portal é do paciente
     * e fica com o papel `client`; a da assinatura é só do owner, fora da matriz.
     */
    public function inMatrix(): bool
    {
        return match ($this) {
            self::PatientsViewOwnPortal, self::BillingManage => false,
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
            self::PatientsExport,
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
