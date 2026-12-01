<?php

declare(strict_types=1);

/**
 * Routes layer (API §2.11). Every route is under /api/v3, declares exactly one primary permission
 * code (API Appendix A) and the audit event its refusals are recorded under, and must appear in
 * openapi/openapi.yaml with the same x-permission (checked by tests/Contract).
 *
 * Not registered, because an unresolved decision blocks them (docs/phase-4-decisions.md):
 *   POST /users/{id}/invitation, POST /users/{id}/password-reset, POST /auth/password/forgot
 *     — sending email needs A11 (and token lifetimes, A5);
 *   POST /system-owners — owner eligibility needs R7.
 * Phase 5 adds volunteer records (§7.4), portal provisioning (§7.2) and /me/profile (§7.3).
 * Phase 6 adds projects, activities, staff (§7.5), assignments (§7.6), tasks (§7.7) and the own
 * projects, assignments and tasks with progress (§7.3); W2 approved.
 * Phase 7 adds task reports (§7.3, §7.8) and file downloads; W4, A9, R17, W9 approved.
 * Phase 8 adds manual hours (§7.3, §7.9); W3 and R9 approved.
 * Not yet: other /me/* endpoints, settings and the business endpoints of Phases 9–11.
 */

use Ehf\Api\Http\Controllers\AccessController;
use Ehf\Api\Http\Controllers\AssignmentController;
use Ehf\Api\Http\Controllers\AuditController;
use Ehf\Api\Http\Controllers\AuthController;
use Ehf\Api\Http\Controllers\FileController;
use Ehf\Api\Http\Controllers\GovernanceController;
use Ehf\Api\Http\Controllers\HealthController;
use Ehf\Api\Http\Controllers\HoursController;
use Ehf\Api\Http\Controllers\ProfileController;
use Ehf\Api\Http\Controllers\ProjectController;
use Ehf\Api\Http\Controllers\ProvisioningController;
use Ehf\Api\Http\Controllers\SelfHoursController;
use Ehf\Api\Http\Controllers\SelfReportController;
use Ehf\Api\Http\Controllers\SelfWorkController;
use Ehf\Api\Http\Controllers\SystemController;
use Ehf\Api\Http\Controllers\TaskController;
use Ehf\Api\Http\Controllers\TaskReportController;
use Ehf\Api\Http\Controllers\UserController;
use Ehf\Api\Http\Controllers\VolunteerController;
use Ehf\Api\Http\RouteAccess;
use Slim\App;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteCollectorProxy;

return static function (App $app): void {
    $access = static function (RouteInterface $route, string $permission, string $audit = '', bool $idempotent = false, bool $tokenLimit = false): void {
        $route->setArgument(RouteAccess::PERMISSION, $permission);
        $route->setArgument(RouteAccess::AUDIT, $audit);
        if ($idempotent) {
            $route->setArgument(RouteAccess::IDEMPOTENT, '1');
        }
        if ($tokenLimit) {
            $route->setArgument(RouteAccess::RATE_LIMIT, RouteAccess::RATE_LIMIT_TOKEN);
        }
    };

    $app->group('/api/v3', function (RouteCollectorProxy $v3) use ($access): void { // not static: Slim binds group closures
        // System (API §7.1, §7.19)
        $access($v3->get('/health', HealthController::class)->setName('health'), RouteAccess::PUBLIC);
        $access($v3->get('/system/health', [SystemController::class, 'health']), 'system.health');

        // Authentication (API §7.1)
        $access($v3->get('/auth/session', [AuthController::class, 'session']), RouteAccess::PUBLIC);
        $access($v3->post('/auth/login', [AuthController::class, 'login']), RouteAccess::PUBLIC, 'auth.login.succeeded');
        $access($v3->post('/auth/logout', [AuthController::class, 'logout']), RouteAccess::SIGNED_IN, 'auth.logout');
        $access($v3->post('/auth/password/change', [AuthController::class, 'changePassword']), RouteAccess::SIGNED_IN, 'auth.password.changed');
        $access($v3->post('/auth/invitations/inspect', [AuthController::class, 'inspectInvitation']), RouteAccess::PUBLIC, '', false, true);
        $access($v3->post('/auth/activate', [AuthController::class, 'activate']), RouteAccess::PUBLIC, 'account.activated', false, true);
        $access($v3->post('/auth/password/reset/inspect', [AuthController::class, 'inspectReset']), RouteAccess::PUBLIC, '', false, true);
        $access($v3->post('/auth/password/reset', [AuthController::class, 'reset']), RouteAccess::PUBLIC, 'auth.reset.completed', false, true);

        // Accounts (API §7.2)
        $access($v3->get('/users', [UserController::class, 'list']), 'accounts.view');
        $access($v3->post('/users', [UserController::class, 'create']), 'accounts.create', 'account.created', true);
        $access($v3->get('/users/{id:[0-9]+}', [UserController::class, 'show']), 'accounts.view');
        $access($v3->patch('/users/{id:[0-9]+}', [UserController::class, 'update']), 'accounts.edit', 'account.updated');
        $access($v3->delete('/users/{id:[0-9]+}/invitation', [UserController::class, 'cancelInvitation']), 'invitations.cancel', 'invitation.cancelled');
        $access($v3->post('/users/{id:[0-9]+}/suspend', [UserController::class, 'suspend']), 'accounts.suspend', 'account.suspended');
        $access($v3->post('/users/{id:[0-9]+}/reactivate', [UserController::class, 'reactivate']), 'accounts.reactivate', 'account.reactivated');
        $access($v3->post('/users/{id:[0-9]+}/deactivate', [UserController::class, 'deactivate']), 'accounts.deactivate', 'account.deactivated');

        // Portal provisioning (API §7.2; W1, AC-6, R18)
        $access($v3->get('/portal-provisioning/candidates', [ProvisioningController::class, 'candidates']), 'accounts.provision');
        $access($v3->post('/volunteers/{id:[0-9]+}/portal-account', [ProvisioningController::class, 'provision']), 'accounts.provision', 'account.provisioned', true);

        // Own profile (API §7.3; R12)
        $access($v3->get('/me/profile', [ProfileController::class, 'show']), 'self.profile.view');
        $access($v3->patch('/me/profile', [ProfileController::class, 'update']), 'self.profile.edit', 'volunteer.self_updated');

        // Own projects, assignments and tasks (API §7.3; W2-13, W2-16, W2-20)
        $access($v3->get('/me/projects', [SelfWorkController::class, 'projects']), 'self.projects.view');
        $access($v3->get('/me/assignments', [SelfWorkController::class, 'assignments']), 'self.projects.view');
        $access($v3->get('/me/tasks', [SelfWorkController::class, 'tasks']), 'self.tasks.view');
        $access($v3->get('/me/tasks/{id:[0-9]+}', [SelfWorkController::class, 'task']), 'self.tasks.view');
        $access($v3->post('/me/tasks/{id:[0-9]+}/progress', [SelfWorkController::class, 'progress']), 'self.tasks.progress', 'task.progress_updated');

        // Own task reports and attachments (API §7.3; W4, A9, W9, FA-1/2)
        $access($v3->get('/me/task-reports', [SelfReportController::class, 'list']), 'self.reports.view');
        $access($v3->post('/me/task-reports', [SelfReportController::class, 'create']), 'self.reports.create', 'task_report.created', true);
        $access($v3->get('/me/task-reports/{id:[0-9]+}', [SelfReportController::class, 'show']), 'self.reports.view');
        $access($v3->patch('/me/task-reports/{id:[0-9]+}', [SelfReportController::class, 'update']), 'self.reports.edit', 'task_report.updated');
        $access($v3->post('/me/task-reports/{id:[0-9]+}/submit', [SelfReportController::class, 'submit']), 'self.reports.submit', 'task_report.submitted', true);
        $access($v3->post('/me/task-reports/{id:[0-9]+}/attachments', [SelfReportController::class, 'addAttachment']), 'self.reports.attachments.add', 'file.uploaded');
        $access($v3->delete('/me/task-reports/{id:[0-9]+}/attachments/{fileId:[0-9]+}', [SelfReportController::class, 'removeAttachment']), 'self.reports.attachments.remove', 'file.removed');

        // Task report review (API §7.8; W4-8, R17, G1)
        $access($v3->get('/task-reports', [TaskReportController::class, 'list']), 'task_reports.view');
        $access($v3->get('/task-reports/{id:[0-9]+}', [TaskReportController::class, 'show']), 'task_reports.view');
        $access($v3->post('/task-reports/{id:[0-9]+}/start-review', [TaskReportController::class, 'startReview']), 'task_reports.decide', 'task_report.review_started');
        $access($v3->post('/task-reports/{id:[0-9]+}/accept', [TaskReportController::class, 'accept']), 'task_reports.decide', 'task_report.accepted');
        $access($v3->post('/task-reports/{id:[0-9]+}/request-correction', [TaskReportController::class, 'requestCorrection']), 'task_reports.decide', 'task_report.correction_requested');

        // Own hours (API §7.3; W3)
        $access($v3->get('/me/hours', [SelfHoursController::class, 'list']), 'self.hours.view');
        $access($v3->post('/me/hours', [SelfHoursController::class, 'submit']), 'self.hours.submit', 'hours.submitted', true);
        $access($v3->get('/me/hours/{id:[0-9]+}', [SelfHoursController::class, 'show']), 'self.hours.view');
        $access($v3->patch('/me/hours/{id:[0-9]+}', [SelfHoursController::class, 'edit']), 'self.hours.edit', 'hours.resubmitted');
        $access($v3->post('/me/hours/{id:[0-9]+}/withdraw', [SelfHoursController::class, 'withdraw']), 'self.hours.withdraw', 'hours.withdrawn');

        // Hours review and approved-hours changes (API §7.9; W3, R9, G1, R17)
        $access($v3->get('/hours', [HoursController::class, 'list']), 'hours.view');
        $access($v3->get('/hours/{id:[0-9]+}', [HoursController::class, 'show']), 'hours.view');
        $access($v3->post('/hours/{id:[0-9]+}/approve', [HoursController::class, 'approve']), 'hours.decide', 'hours.approved');
        $access($v3->post('/hours/{id:[0-9]+}/reject', [HoursController::class, 'reject']), 'hours.decide', 'hours.rejected');
        $access($v3->post('/hours/{id:[0-9]+}/request-correction', [HoursController::class, 'requestCorrection']), 'hours.decide', 'hours.correction_requested');
        $access($v3->post('/hours/{id:[0-9]+}/correct', [HoursController::class, 'correct']), 'hours.approved.correct', 'hours.corrected');
        $access($v3->post('/hours/{id:[0-9]+}/void', [HoursController::class, 'void']), 'hours.approved.void', 'hours.voided');

        // File downloads: access follows the owning record (API §7.8, §10; SEC-3)
        $access($v3->get('/files/{id:[0-9]+}/download', [FileController::class, 'download']), RouteAccess::SERVICE_CHECKED, 'file.downloaded');

        // Projects, activities and staff (API §7.5; W2-1 – W2-6)
        $access($v3->get('/projects', [ProjectController::class, 'list']), 'projects.browse');
        $access($v3->post('/projects', [ProjectController::class, 'create']), 'projects.create', 'project.created', true);
        $access($v3->get('/projects/{id:[0-9]+}', [ProjectController::class, 'show']), 'projects.view');
        $access($v3->patch('/projects/{id:[0-9]+}', [ProjectController::class, 'update']), 'projects.edit', 'project.updated');
        $access($v3->post('/projects/{id:[0-9]+}/status-changes', [ProjectController::class, 'changeStatus']), 'projects.status.change', 'project.status_changed');
        $access($v3->get('/projects/{id:[0-9]+}/activities', [ProjectController::class, 'activities']), 'projects.view');
        $access($v3->post('/projects/{id:[0-9]+}/activities', [ProjectController::class, 'addActivity']), 'project_activities.create', 'project.activity_created', true);
        $access($v3->patch('/projects/{id:[0-9]+}/activities/{aid:[0-9]+}', [ProjectController::class, 'renameActivity']), 'project_activities.edit', 'project.activity_updated');
        $access($v3->post('/projects/{id:[0-9]+}/activities/{aid:[0-9]+}/deactivate', [ProjectController::class, 'deactivateActivity']), 'project_activities.deactivate', 'project.activity_deactivated');
        $access($v3->get('/projects/{id:[0-9]+}/staff', [ProjectController::class, 'staff']), 'projects.view');
        $access($v3->post('/projects/{id:[0-9]+}/staff', [ProjectController::class, 'addStaff']), 'project_staff.add', 'project.staff_added', true);
        $access($v3->delete('/projects/{id:[0-9]+}/staff/{sid:[0-9]+}', [ProjectController::class, 'removeStaff']), 'project_staff.remove', 'project.staff_removed');

        // Assignments (API §7.6; W1, W2-7 – W2-10, W2-18)
        $access($v3->get('/assignments', [AssignmentController::class, 'list']), 'assignments.browse');
        $access($v3->post('/assignments', [AssignmentController::class, 'create']), 'assignments.create', 'assignment.created', true);
        $access($v3->patch('/assignments/{id:[0-9]+}', [AssignmentController::class, 'update']), 'assignments.edit', 'assignment.updated');
        $access($v3->post('/assignments/{id:[0-9]+}/end', [AssignmentController::class, 'end']), 'assignments.end', 'assignment.ended');

        // Tasks (API §7.7; W2-11 – W2-18, W2-20)
        $access($v3->get('/tasks', [TaskController::class, 'list']), 'tasks.browse');
        $access($v3->post('/tasks', [TaskController::class, 'create']), 'tasks.create', 'task.created', true);
        $access($v3->get('/tasks/{id:[0-9]+}', [TaskController::class, 'show']), 'tasks.view');
        $access($v3->patch('/tasks/{id:[0-9]+}', [TaskController::class, 'update']), 'tasks.edit', 'task.updated');
        $access($v3->get('/tasks/{id:[0-9]+}/events', [TaskController::class, 'events']), 'tasks.view');
        $access($v3->post('/tasks/{id:[0-9]+}/assign', [TaskController::class, 'assign']), 'tasks.assign', 'task.assigned');
        $access($v3->post('/tasks/{id:[0-9]+}/status-changes', [TaskController::class, 'changeStatus']), 'tasks.status.change', 'task.status_changed');

        // Volunteer records and confidential notes (API §7.4; W1, R6)
        $access($v3->get('/volunteers', [VolunteerController::class, 'list']), 'volunteers.browse');
        $access($v3->post('/volunteers', [VolunteerController::class, 'create']), 'volunteers.create', 'volunteer.created', true);
        $access($v3->get('/volunteers/{id:[0-9]+}', [VolunteerController::class, 'show']), 'volunteers.view');
        $access($v3->patch('/volunteers/{id:[0-9]+}', [VolunteerController::class, 'update']), 'volunteers.edit', 'volunteer.updated');
        $access($v3->post('/volunteers/{id:[0-9]+}/accept', [VolunteerController::class, 'accept']), 'volunteers.accept', 'volunteer.accepted');
        $access($v3->post('/volunteers/{id:[0-9]+}/status-changes', [VolunteerController::class, 'changeStatus']), 'volunteers.status.change', 'volunteer.status_changed');
        $access($v3->get('/volunteers/{id:[0-9]+}/status-history', [VolunteerController::class, 'history']), 'volunteers.view');
        $access($v3->get('/volunteers/{id:[0-9]+}/notes', [VolunteerController::class, 'notes']), 'confidential.volunteer_notes.view', 'note.viewed');
        $access($v3->post('/volunteers/{id:[0-9]+}/notes', [VolunteerController::class, 'addNote']), 'confidential.volunteer_notes.create', 'note.created', true);

        // Roles, grants, catalogues and sessions (API §7.2)
        $access($v3->get('/users/{id:[0-9]+}/roles', [AccessController::class, 'roles']), 'roles.view');
        $access($v3->post('/users/{id:[0-9]+}/roles', [AccessController::class, 'assignRole']), 'roles.assign_ordinary', 'role.assigned', true);
        $access($v3->delete('/users/{id:[0-9]+}/roles/{assignmentId:[0-9]+}', [AccessController::class, 'removeRole']), 'roles.remove_ordinary', 'role.removed');
        $access($v3->get('/users/{id:[0-9]+}/grants', [AccessController::class, 'grants']), 'grants.view');
        $access($v3->post('/users/{id:[0-9]+}/grants', [AccessController::class, 'createGrant']), 'grants.create', 'permission.granted', true);
        $access($v3->delete('/users/{id:[0-9]+}/grants/{grantId:[0-9]+}', [AccessController::class, 'revokeGrant']), 'grants.revoke', 'permission.revoked');
        $access($v3->get('/roles', [AccessController::class, 'roleCatalogue']), 'roles.view');
        $access($v3->get('/permissions', [AccessController::class, 'permissionCatalogue']), 'roles.view');
        $access($v3->get('/sessions', [AccessController::class, 'sessions']), 'sessions.view');
        $access($v3->delete('/sessions/{id:[a-f0-9]{64}}', [AccessController::class, 'revokeSession']), 'sessions.revoke', 'session.revoked');
        $access($v3->post('/users/{id:[0-9]+}/sessions/revoke-all', [AccessController::class, 'revokeAllSessions']), 'sessions.revoke', 'session.revoked');

        // System Owner governance (API §7.17)
        $access($v3->get('/system-owners', [GovernanceController::class, 'owners']), 'owners.view');
        $access($v3->delete('/system-owners/{userId:[0-9]+}', [GovernanceController::class, 'removeOwner']), 'owners.remove', 'owner.removed');
        $access($v3->post('/system-owners/technical-manager-assignments', [GovernanceController::class, 'grantTechnicalManager']), 'roles.technical_manager.grant', 'role.technical_manager.granted', true);
        $access($v3->delete('/system-owners/technical-manager-assignments/{assignmentId:[0-9]+}', [GovernanceController::class, 'revokeTechnicalManager']), 'roles.technical_manager.revoke', 'role.technical_manager.revoked');
        $access($v3->get('/operational-exceptions', [GovernanceController::class, 'exceptions']), 'exceptions.view');
        $access($v3->post('/operational-exceptions', [GovernanceController::class, 'createException']), 'exceptions.create', 'exception.created', true);
        $access($v3->post('/operational-exceptions/{id:[0-9]+}/authorise', [GovernanceController::class, 'authoriseException']), 'exceptions.authorise', 'exception.authorised');
        $access($v3->post('/operational-exceptions/{id:[0-9]+}/reject', [GovernanceController::class, 'rejectException']), 'exceptions.reject', 'exception.rejected');
        $access($v3->post('/operational-exceptions/{id:[0-9]+}/revoke', [GovernanceController::class, 'revokeException']), 'exceptions.revoke', 'exception.revoked');

        // Audit (API §7.18)
        $access($v3->get('/audit-logs/security', [AuditController::class, 'security']), 'audit.security.view');
        $access($v3->get('/audit-logs/operational', [AuditController::class, 'operational']), 'audit.operational.view');
        $access($v3->get('/audit-logs/verify', [AuditController::class, 'verify']), 'audit.verify');
        $access($v3->get('/audit-logs/{id:[0-9]+}', [AuditController::class, 'show']), RouteAccess::SERVICE_CHECKED);
    });
};
