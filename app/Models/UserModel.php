<?php

namespace App\Models;

use App\Libraries\RecordRevision;
use App\Libraries\PersonNameSearch;
use CodeIgniter\Model;

class UserModel extends Model
{
    /** Personal and doctor forms both display this identity. Never include credentials or login activity. */
    public static function contactRevision(int $clinic, array|object $user): string
    {
        $row = (array) $user;
        return RecordRevision::of('user_contact', [
            'clinic_id' => $clinic,
            'id' => (int) $row['id'],
            'first_name' => $row['first_name'] ?? null,
            'last_name' => $row['last_name'] ?? null,
            'phone' => $row['phone'] ?? null,
            'email' => $row['email'] ?? null,
        ]);
    }

    protected $table = 'users';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'first_name',
        'last_name',
        'email',
        'username',
        'password',
        'role',
        'department',
        'phone',
        'address',
        'hire_date',
        'active',
        'last_login',
        // Doctor-specific fields
        'license_number',
        'specialization',
        'years_experience',
        'consultation_fee',
        'medical_qualifications',
        'availability_schedule',
        'created_on',
        'created_at',
        'updated_at'
    ];

    // Dates
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    // Validation
    protected $validationRules = [
        'first_name' => 'required|min_length[2]|max_length[50]',
        'last_name' => 'required|min_length[2]|max_length[50]',
        'email' => 'required|valid_email|is_unique[users.email,id,{id}]',
        'username' => 'required|min_length[3]|max_length[30]|is_unique[users.username,id,{id}]',
        'password' => 'permit_empty|min_length[8]|max_length[255]',
        'role' => 'permit_empty|integer',
        'department' => 'permit_empty|in_list[dental,orthodontics,oral_surgery,periodontics,pediatrics,general,endodontics,prosthodontics]',
        'phone' => 'permit_empty|min_length[10]|max_length[20]',
        'address' => 'permit_empty|max_length[500]',
        'hire_date' => 'permit_empty|valid_date',
        'active' => 'required|in_list[0,1]',
    ];

    protected $validationMessages = [
        'first_name' => [
            'required' => 'First name is required',
            'min_length' => 'First name must be at least 2 characters long',
            'max_length' => 'First name cannot exceed 50 characters'
        ],
        'last_name' => [
            'required' => 'Last name is required',
            'min_length' => 'Last name must be at least 2 characters long',
            'max_length' => 'Last name cannot exceed 50 characters'
        ],
        'email' => [
            'required' => 'Email is required',
            'valid_email' => 'Please enter a valid email address',
            'is_unique' => 'This email is already registered'
        ],
        'username' => [
            'required' => 'Username is required',
            'min_length' => 'Username must be at least 3 characters long',
            'max_length' => 'Username cannot exceed 30 characters',
            'is_unique' => 'This username is already taken'
        ],
        'password' => [
            'min_length' => 'Password must be at least 8 characters long',
            'max_length' => 'Password cannot exceed 255 characters'
        ],
        'role' => [
            'required' => 'Role is required',
            'in_list' => 'Invalid role selected'
        ],
        'hire_date' => [
            'required' => 'Hire date is required',
            'valid_date' => 'Invalid date format'
        ],
        'status' => [
            'required' => 'Status is required',
            'in_list' => 'Invalid status selected'
        ]
    ];

    protected $skipValidation = false;
    protected $cleanValidationRules = true;

    // Callbacks
    protected $allowCallbacks = true;
    protected $beforeInsert = ['hashPassword'];
    protected $afterInsert = [];
    protected $beforeUpdate = ['hashPassword'];
    protected $afterUpdate = [];
    protected $beforeFind = [];
    protected $afterFind = [];
    protected $beforeDelete = [];
    protected $afterDelete = [];

    protected function hashPassword(array $data)
    {
        if (isset($data['data']['password']) && !empty($data['data']['password'])) {
            $data['data']['password'] = password_hash($data['data']['password'], PASSWORD_DEFAULT);
        }
        return $data;
    }

    public function staffPage(int $clinicId, array $filters, int $page): array
    {
        $size = 100;
        $members = $this->db->table('clinic_users m')
            ->join('users u', 'u.id = m.user_id')
            ->where('m.clinic_id', $clinicId);
        $totals = (clone $members)->select("COUNT(*) AS total_users,
            SUM(m.status = 'active') AS active_users, SUM(u.active = 1) AS globally_active_users", false)
            ->get()->getRowArray();

        // Keep memberships visible even when their role is missing or out of scope.
        $members->join('roles r', "r.id = m.role_id AND (r.clinic_id IS NULL OR r.clinic_id = m.clinic_id) AND r.slug != 'super_admin'", 'left');
        if ($filters['role']) {
            $role = (int)$filters['role'];
            $members->where((new RoleModel($this->db))->assignmentCondition('m', $role, $clinicId), null, false);
        }
        if ($filters['status'] !== '') {
            $members->where('m.status', $filters['status']);
        }
        if ($filters['search'] !== '') {
            $term = PersonNameSearch::normalize($filters['search']);
            if ($term !== '') {
                // LOCATE treats percent and underscore literally; PersonNameSearch escapes LIKE wildcards.
                $needle = $this->db->escape($term);
                $members->groupStart();
                PersonNameSearch::whereFullName($members, 'u.first_name', 'u.last_name', $term);
                $members->orWhere("LOCATE($needle, u.email) > 0", null, false)
                    ->orWhere("LOCATE($needle, u.phone) > 0", null, false)
                    ->orWhere("LOCATE($needle, r.name) > 0", null, false);
                if ($this->db->tableExists('clinic_membership_roles')) {
                    $roles = new RoleModel($this->db);
                    $matches = $roles->where("LOCATE($needle, name)>0", null, false)
                        ->groupStart()->where('clinic_id', null)->orWhere('clinic_id', $clinicId)->groupEnd()->findAll();
                    $ids = implode(',', array_map('intval', $roles->extraRoleIds($matches)));
                    if ($ids !== '') {
                        $members->orWhere("(m.status='active' AND u.active=1 AND r.is_active=1 AND EXISTS (
                            SELECT 1 FROM clinic_membership_roles x WHERE x.membership_id=m.id AND x.role_id IN ($ids)))", null, false);
                    }
                }
                if (mb_stripos(lang('UserRole.doctor'), $term) !== false) {
                    $members->orGroupStart()->where('r.slug', 'doctor')->where('r.name', 'Doctor')->groupEnd();
                }
                $members->groupEnd();
            }
        }
        $filtered = (clone $members)->countAllResults();
        $pages = max(1, (int) ceil($filtered / $size));
        $page = max(1, min($pages, $page));
        $users = $members->select('u.id, u.first_name, u.last_name, u.email, u.phone, u.active,
                m.id AS membership_id, m.updated_at AS membership_updated, m.role_id AS assigned_role_id, m.status AS membership_status, r.id AS role_id, r.slug, r.name AS role_name, r.is_doctor')
            ->orderBy('u.first_name')->orderBy('u.id')
            ->get($size, ($page - 1) * $size)->getResult();
        $totals['inactive_users'] = $totals['total_users'] - $totals['active_users'];
        $totals['globally_disabled_users'] = $totals['total_users'] - $totals['globally_active_users'];
        return array_map('intval', $totals) + compact('users', 'page', 'pages', 'filtered', 'filters');
    }

    public function getUsersByClinic($clinicId)
    {
        return $this->select('users.*, 
                            clinic_users.role_id as clinic_role_id,
                            clinic_users.status as membership_status,
                            CASE 
                                WHEN last_login IS NULL THEN "never"
                                WHEN last_login < DATE_SUB(NOW(), INTERVAL 30 DAY) THEN "inactive"
                                ELSE "active"
                            END as login_status')
                    ->join('clinic_users', 'clinic_users.user_id = users.id')
                    ->where('clinic_users.clinic_id', $clinicId)
                    ->orderBy('users.first_name', 'ASC')
                    ->findAll();
    }

    public function getUsersWithStats()
    {
        return $this->select('users.*, 
                            CASE 
                                WHEN last_login IS NULL THEN "never"
                                WHEN last_login < DATE_SUB(NOW(), INTERVAL 30 DAY) THEN "inactive"
                                ELSE "active"
                            END as login_status')
                    ->orderBy('first_name', 'ASC')
                    ->findAll();
    }

    public function getActiveUsers()
    {
        return $this->where('active', 1)
                    ->orderBy('first_name', 'ASC')
                    ->findAll();
    }

    public function getUsersByRole($role)
    {
        return $this->where('role', $role)
                    ->where('active', 1)
                    ->orderBy('first_name', 'ASC')
                    ->findAll();
    }

    public function getUsersByDepartment($department)
    {
        return $this->where('department', $department)
                    ->where('active', 1)
                    ->orderBy('first_name', 'ASC')
                    ->findAll();
    }

    public function getUserStats()
    {
        return [
            'total' => $this->countAllResults(),
            'active' => $this->where('active', 1)->countAllResults(),
            'inactive' => $this->where('active', 0)->countAllResults(),
        ];
    }

    public function getRoleStats()
    {
        return $this->select('role, COUNT(*) as count')
                    ->groupBy('role')
                    ->orderBy('count', 'DESC')
                    ->findAll();
    }

    public function getDepartmentStats()
    {
        return $this->select('department, COUNT(*) as count')
                    ->where('department IS NOT NULL')
                    ->groupBy('department')
                    ->orderBy('count', 'DESC')
                    ->findAll();
    }

    public function searchUsers($searchTerm)
    {
        $searchTerm = PersonNameSearch::normalize((string) $searchTerm);
        $query = $this;
        if ($searchTerm !== '') {
            $literal = PersonNameSearch::literal($this, $searchTerm);
            $query = $this->groupStart();
            PersonNameSearch::whereFullName($query, 'first_name', 'last_name', $searchTerm);
            $query->orLike('email', $literal)
                ->orLike('username', $literal)
                ->orLike('role', $literal)
                ->orLike('department', $literal)
                ->groupEnd();
        }
        return $query->orderBy('first_name', 'ASC')
                    ->findAll();
    }

    public function getRecentUsers($limit = 10)
    {
        return $this->orderBy('created_at', 'DESC')
                    ->limit($limit)
                    ->findAll();
    }

    public function getInactiveUsers($days = 30)
    {
        $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        return $this->where('last_login <', $cutoffDate)
                    ->orWhere('last_login IS NULL')
                    ->where('status', 'active')
                    ->orderBy('last_login', 'ASC')
                    ->findAll();
    }

    public function updateLastLogin($userId)
    {
        return $this->update($userId, ['last_login' => date('Y-m-d H:i:s')]);
    }

    public function authenticate($username, $password)
    {
        $user = $this->where('username', $username)
                     ->orWhere('email', $username)
                     ->where('status', 'active')
                     ->first();

        if ($user && password_verify($password, $user['password'])) {
            $this->updateLastLogin($user['id']);
            return $user;
        }

        return false;
    }

    public function getUserPermissions($role)
    {
        $permissions = [
            'admin' => [
                'dashboard' => ['read'],
                'patients' => ['read', 'create', 'update', 'delete'],
                'examinations' => ['read', 'create', 'update', 'delete'],
                'appointments' => ['read', 'create', 'update', 'delete'],
                'treatments' => ['read', 'create', 'update', 'delete'],
                'prescriptions' => ['read', 'create', 'update', 'delete'],
                'finance' => ['read', 'create', 'update', 'delete'],
                'reports' => ['read', 'export'],
                'inventory' => ['read', 'create', 'update', 'delete'],
                'settings' => ['read', 'update'],
                'users' => ['read', 'create', 'update', 'delete'],
            ],
            'doctor' => [
                'dashboard' => ['read'],
                'patients' => ['read', 'create', 'update'],
                'examinations' => ['read', 'create', 'update'],
                'appointments' => ['read', 'create', 'update'],
                'treatments' => ['read', 'create', 'update'],
                'prescriptions' => ['read', 'create', 'update'],
                'finance' => ['read'],
                'reports' => ['read'],
                'inventory' => ['read'],
            ],
            'receptionist' => [
                'dashboard' => ['read'],
                'patients' => ['read', 'create', 'update'],
                'examinations' => ['read'],
                'appointments' => ['read', 'create', 'update', 'delete'],
                'treatments' => ['read'],
                'prescriptions' => ['read'],
                'finance' => ['read', 'create', 'update'],
                'reports' => ['read'],
                'inventory' => ['read'],
            ],
            'assistant' => [
                'dashboard' => ['read'],
                'patients' => ['read'],
                'examinations' => ['read', 'create', 'update'],
                'appointments' => ['read'],
                'treatments' => ['read'],
                'prescriptions' => ['read'],
                'finance' => ['read'],
                'reports' => ['read'],
                'inventory' => ['read'],
            ],
            'manager' => [
                'dashboard' => ['read'],
                'patients' => ['read', 'create', 'update'],
                'examinations' => ['read', 'create', 'update'],
                'appointments' => ['read', 'create', 'update', 'delete'],
                'treatments' => ['read', 'create', 'update'],
                'prescriptions' => ['read', 'create', 'update'],
                'finance' => ['read', 'create', 'update', 'delete'],
                'reports' => ['read', 'export'],
                'inventory' => ['read', 'create', 'update'],
                'users' => ['read', 'create', 'update'],
            ],
        ];

        return $permissions[$role] ?? [];
    }

    public function hasPermission($role, $module, $action)
    {
        $permissions = $this->getUserPermissions($role);
        return isset($permissions[$module]) && in_array($action, $permissions[$module]);
    }

    /**
     * Find a user by ID scoped to a clinic
     */
    public function findByClinic($clinicId, $userId)
    {
        return $this->select('users.*, clinic_users.role_id as clinic_role_id, clinic_users.status as membership_status')
                    ->join('clinic_users', 'clinic_users.user_id = users.id')
                    ->where('clinic_users.clinic_id', $clinicId)
                    ->where('users.id', $userId)
                    ->first();
    }

}
