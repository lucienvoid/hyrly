<?php

namespace App\Enums;

enum OrganizationRole: string
{
    case OrganizationOwner = 'organization_owner';
    case OrganizationAdmin = 'organization_admin';
    case HrAdmin = 'hr_admin';
    case HrManager = 'hr_manager';
    case HrExecutive = 'hr_executive';
    case Recruiter = 'recruiter';
    case Interviewer = 'interviewer';
    case PayrollOfficer = 'payroll_officer';
    case AttendanceManager = 'attendance_manager';
    case DepartmentManager = 'department_manager';
    case TeamLead = 'team_lead';
    case Employee = 'employee';
    case FinanceOfficer = 'finance_officer';
    case ClientHiringManager = 'client_hiring_manager';

    public function label(): string
    {
        return match ($this) {
            self::OrganizationOwner => 'Organization Owner',
            self::OrganizationAdmin => 'Organization Admin',
            self::HrAdmin => 'HR Admin',
            self::HrManager => 'HR Manager',
            self::HrExecutive => 'HR Executive',
            self::Recruiter => 'Recruiter',
            self::Interviewer => 'Interviewer',
            self::PayrollOfficer => 'Payroll Officer',
            self::AttendanceManager => 'Attendance Manager',
            self::DepartmentManager => 'Department Manager',
            self::TeamLead => 'Team Lead',
            self::Employee => 'Employee',
            self::FinanceOfficer => 'Finance Officer',
            self::ClientHiringManager => 'Client Hiring Manager',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::OrganizationOwner => 'Full ownership and billing authority within the organization.',
            self::OrganizationAdmin => 'Administrative access to organization settings and memberships.',
            self::HrAdmin => 'Full HR operations and employee lifecycle administration.',
            self::HrManager => 'Manages HR workflows, policies, and team operations.',
            self::HrExecutive => 'Executes day-to-day HR tasks and onboarding workflows.',
            self::Recruiter => 'Manages requisitions, candidates, and hiring pipelines.',
            self::Interviewer => 'Conducts interviews and submits structured feedback.',
            self::PayrollOfficer => 'Manages payroll runs, compensation, and statutory reports.',
            self::AttendanceManager => 'Oversees shifts, schedules, leave, and attendance records.',
            self::DepartmentManager => 'Manages people and approvals within assigned departments.',
            self::TeamLead => 'Coordinates team operations and first-level approvals.',
            self::Employee => 'Self-service access to personal employee records and requests.',
            self::FinanceOfficer => 'Financial review, expense oversight, and billing visibility.',
            self::ClientHiringManager => 'External hiring manager reviewing assigned candidate pipelines.',
        };
    }
}
