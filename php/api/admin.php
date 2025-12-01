<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../config.php';
require_once '../includes/functions.php';

// التحقق من صلاحيات الأدمن
if (!isset($_SESSION['user_id']) || $_SESSION['user_type'] !== 'admin') {
    Response::error('غير مصرح لك بالوصول', null, 403);
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$data = json_decode(file_get_contents('php://input'), true) ?? $_REQUEST;
$db = Database::getInstance()->getConnection();

switch ($action) {
    // ==================== إدارة المستخدمين ====================
    case 'get_users':
        $page = (int)($_GET['page'] ?? 1);
        $limit = 20;
        $offset = ($page - 1) * $limit;
        $search = $_GET['search'] ?? '';
        $user_type = $_GET['user_type'] ?? '';
        
        $query = "SELECT u.*, 
                  CASE 
                      WHEN u.user_type = 'job_seeker' THEN js.headline
                      WHEN u.user_type = 'employer' THEN e.company_name
                      ELSE NULL
                  END as extra_info
                  FROM users u
                  LEFT JOIN job_seekers js ON u.id = js.user_id
                  LEFT JOIN employers e ON u.id = e.user_id
                  WHERE 1=1";
        
        if ($search) {
            $search_escaped = Security::sanitizeSQL($search);
            $query .= " AND (u.full_name LIKE '%$search_escaped%' OR u.email LIKE '%$search_escaped%' OR u.username LIKE '%$search_escaped%')";
        }
        
        if ($user_type) {
            $user_type_escaped = Security::sanitizeSQL($user_type);
            $query .= " AND u.user_type = '$user_type_escaped'";
        }
        
        $query .= " ORDER BY u.created_at DESC LIMIT $offset, $limit";
        
        $result = $db->query($query);
        $users = $result->fetch_all(MYSQLI_ASSOC);
        
        // حساب العدد الكلي
        $count_query = "SELECT COUNT(*) as total FROM users u WHERE 1=1";
        if ($search) {
            $count_query .= " AND (u.full_name LIKE '%$search_escaped%' OR u.email LIKE '%$search_escaped%')";
        }
        if ($user_type) {
            $count_query .= " AND u.user_type = '$user_type_escaped'";
        }
        $total = $db->query($count_query)->fetch_assoc()['total'];
        
        Response::success('تم جلب المستخدمين', [
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]);
        break;

    case 'add_user':
        if ($method !== 'POST') {
            Response::error('الطريقة غير مسموحة', null, 405);
        }
        
        $user = new User();
        $result = $user->register([
            'username' => Security::validateInput($data['username']),
            'email' => Security::validateInput($data['email']),
            'password' => $data['password'],
            'phone' => Security::validateInput($data['phone'] ?? ''),
            'full_name' => Security::validateInput($data['full_name']),
            'user_type' => $data['user_type'],
            'company_name' => $data['company_name'] ?? ''
        ]);
        
        if ($result['success']) {
            Response::success('تم إضافة المستخدم بنجاح', $result);
        } else {
            Response::error($result['message']);
        }
        break;

    case 'update_user':
        if ($method !== 'POST' && $method !== 'PUT') {
            Response::error('الطريقة غير مسموحة', null, 405);
        }
        
        $userId = (int)$data['user_id'];
        $updates = [];
        $params = [];
        $types = '';
        
        if (isset($data['full_name'])) {
            $updates[] = "full_name = ?";
            $params[] = Security::validateInput($data['full_name']);
            $types .= 's';
        }
        if (isset($data['email'])) {
            $updates[] = "email = ?";
            $params[] = Security::validateInput($data['email']);
            $types .= 's';
        }
        if (isset($data['phone'])) {
            $updates[] = "phone = ?";
            $params[] = Security::validateInput($data['phone']);
            $types .= 's';
        }
        if (isset($data['status'])) {
            $updates[] = "status = ?";
            $params[] = $data['status'];
            $types .= 's';
        }
        
        if (empty($updates)) {
            Response::error('لا توجد بيانات للتحديث');
        }
        
        $params[] = $userId;
        $types .= 'i';
        
        $query = "UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?";
        $stmt = $db->prepare($query);
        $stmt->bind_param($types, ...$params);
        
        if ($stmt->execute()) {
            Response::success('تم تحديث المستخدم بنجاح');
        } else {
            Response::error('فشل التحديث');
        }
        break;

    case 'delete_user':
        if ($method !== 'DELETE' && $method !== 'POST') {
            Response::error('الطريقة غير مسموحة', null, 405);
        }
        
        $userId = (int)($data['user_id'] ?? $_GET['user_id']);
        
        if ($userId === $_SESSION['user_id']) {
            Response::error('لا يمكنك حذف حسابك الخاص');
        }
        
        $stmt = $db->prepare("DELETE FROM users WHERE id = ?");
        $stmt->bind_param('i', $userId);
        
        if ($stmt->execute()) {
            Response::success('تم حذف المستخدم بنجاح');
        } else {
            Response::error('فشل الحذف');
        }
        break;

    case 'toggle_user_status':
        $userId = (int)$data['user_id'];
        $newStatus = $data['status'];
        
        $stmt = $db->prepare("UPDATE users SET status = ? WHERE id = ?");
        $stmt->bind_param('si', $newStatus, $userId);
        
        if ($stmt->execute()) {
            Response::success('تم تغيير حالة المستخدم');
        } else {
            Response::error('فشل التحديث');
        }
        break;

    // ==================== إدارة الشركات ====================
    case 'get_companies':
        $page = (int)($_GET['page'] ?? 1);
        $limit = 20;
        $offset = ($page - 1) * $limit;
        $search = $_GET['search'] ?? '';
        $verification = $_GET['verification'] ?? '';
        
        $query = "SELECT e.*, u.email, u.full_name, u.phone, u.status, u.created_at
                  FROM employers e
                  INNER JOIN users u ON e.user_id = u.id
                  WHERE 1=1";
        
        if ($search) {
            $search_escaped = Security::sanitizeSQL($search);
            $query .= " AND (e.company_name LIKE '%$search_escaped%' OR u.email LIKE '%$search_escaped%')";
        }
        
        if ($verification) {
            $verification_escaped = Security::sanitizeSQL($verification);
            $query .= " AND e.verification_status = '$verification_escaped'";
        }
        
        $query .= " ORDER BY e.created_at DESC LIMIT $offset, $limit";
        
        $result = $db->query($query);
        $companies = $result->fetch_all(MYSQLI_ASSOC);
        
        $count_query = "SELECT COUNT(*) as total FROM employers e INNER JOIN users u ON e.user_id = u.id WHERE 1=1";
        if ($search) {
            $count_query .= " AND (e.company_name LIKE '%$search_escaped%' OR u.email LIKE '%$search_escaped%')";
        }
        if ($verification) {
            $count_query .= " AND e.verification_status = '$verification_escaped'";
        }
        $total = $db->query($count_query)->fetch_assoc()['total'];
        
        Response::success('تم جلب الشركات', [
            'companies' => $companies,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]);
        break;

    case 'update_company':
        $companyId = (int)$data['company_id'];
        $updates = [];
        $params = [];
        $types = '';
        
        if (isset($data['company_name'])) {
            $updates[] = "company_name = ?";
            $params[] = Security::validateInput($data['company_name']);
            $types .= 's';
        }
        if (isset($data['verification_status'])) {
            $updates[] = "verification_status = ?";
            $params[] = $data['verification_status'];
            $types .= 's';
        }
        if (isset($data['subscription_status'])) {
            $updates[] = "subscription_status = ?";
            $params[] = $data['subscription_status'];
            $types .= 's';
        }
        
        if (empty($updates)) {
            Response::error('لا توجد بيانات للتحديث');
        }
        
        $params[] = $companyId;
        $types .= 'i';
        
        $query = "UPDATE employers SET " . implode(', ', $updates) . " WHERE id = ?";
        $stmt = $db->prepare($query);
        $stmt->bind_param($types, ...$params);
        
        if ($stmt->execute()) {
            Response::success('تم تحديث الشركة بنجاح');
        } else {
            Response::error('فشل التحديث');
        }
        break;

    case 'delete_company':
        $companyId = (int)($data['company_id'] ?? $_GET['company_id']);
        
        $stmt = $db->prepare("SELECT user_id FROM employers WHERE id = ?");
        $stmt->bind_param('i', $companyId);
        $stmt->execute();
        $company = $stmt->get_result()->fetch_assoc();
        
        if ($company) {
            $stmt = $db->prepare("DELETE FROM users WHERE id = ?");
            $stmt->bind_param('i', $company['user_id']);
            
            if ($stmt->execute()) {
                Response::success('تم حذف الشركة بنجاح');
            } else {
                Response::error('فشل الحذف');
            }
        } else {
            Response::error('الشركة غير موجودة');
        }
        break;

    case 'verify_company':
        $companyId = (int)$data['company_id'];
        $status = $data['verification_status']; // 'verified' or 'rejected'
        
        $stmt = $db->prepare("UPDATE employers SET verification_status = ? WHERE id = ?");
        $stmt->bind_param('si', $status, $companyId);
        
        if ($stmt->execute()) {
            Response::success('تم تحديث حالة التحقق');
        } else {
            Response::error('فشل التحديث');
        }
        break;

    // ==================== إدارة الوظائف ====================
    case 'get_jobs':
        $page = (int)($_GET['page'] ?? 1);
        $limit = 20;
        $offset = ($page - 1) * $limit;
        $search = $_GET['search'] ?? '';
        $status = $_GET['status'] ?? '';
        
        $query = "SELECT j.*, e.company_name, u.email,
                  (SELECT COUNT(*) FROM job_applications WHERE job_id = j.id) as applications_count
                  FROM jobs j
                  INNER JOIN employers e ON j.employer_id = e.id
                  INNER JOIN users u ON e.user_id = u.id
                  WHERE 1=1";
        
        if ($search) {
            $search_escaped = Security::sanitizeSQL($search);
            $query .= " AND (j.job_title_ar LIKE '%$search_escaped%' OR j.job_title_en LIKE '%$search_escaped%' OR e.company_name LIKE '%$search_escaped%')";
        }
        
        if ($status) {
            $status_escaped = Security::sanitizeSQL($status);
            $query .= " AND j.status = '$status_escaped'";
        }
        
        $query .= " ORDER BY j.posted_date DESC LIMIT $offset, $limit";
        
        $result = $db->query($query);
        $jobs = $result->fetch_all(MYSQLI_ASSOC);
        
        $count_query = "SELECT COUNT(*) as total FROM jobs j INNER JOIN employers e ON j.employer_id = e.id WHERE 1=1";
        if ($search) {
            $count_query .= " AND (j.job_title_ar LIKE '%$search_escaped%' OR e.company_name LIKE '%$search_escaped%')";
        }
        if ($status) {
            $count_query .= " AND j.status = '$status_escaped'";
        }
        $total = $db->query($count_query)->fetch_assoc()['total'];
        
        Response::success('تم جلب الوظائف', [
            'jobs' => $jobs,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]);
        break;

    case 'update_job':
        $jobId = (int)$data['job_id'];
        $updates = [];
        $params = [];
        $types = '';
        
        if (isset($data['status'])) {
            $updates[] = "status = ?";
            $params[] = $data['status'];
            $types .= 's';
        }
        if (isset($data['featured'])) {
            $updates[] = "featured = ?";
            $params[] = (int)$data['featured'];
            $types .= 'i';
        }
        
        if (empty($updates)) {
            Response::error('لا توجد بيانات للتحديث');
        }
        
        $params[] = $jobId;
        $types .= 'i';
        
        $query = "UPDATE jobs SET " . implode(', ', $updates) . " WHERE id = ?";
        $stmt = $db->prepare($query);
        $stmt->bind_param($types, ...$params);
        
        if ($stmt->execute()) {
            Response::success('تم تحديث الوظيفة بنجاح');
        } else {
            Response::error('فشل التحديث');
        }
        break;

    case 'delete_job':
        $jobId = (int)($data['job_id'] ?? $_GET['job_id']);
        
        $stmt = $db->prepare("DELETE FROM jobs WHERE id = ?");
        $stmt->bind_param('i', $jobId);
        
        if ($stmt->execute()) {
            Response::success('تم حذف الوظيفة بنجاح');
        } else {
            Response::error('فشل الحذف');
        }
        break;

    case 'approve_job':
        $jobId = (int)$data['job_id'];
        $status = $data['status']; // 'active' or 'rejected'
        
        $stmt = $db->prepare("UPDATE jobs SET status = ? WHERE id = ?");
        $stmt->bind_param('si', $status, $jobId);
        
        if ($stmt->execute()) {
            Response::success('تم تحديث حالة الوظيفة');
        } else {
            Response::error('فشل التحديث');
        }
        break;

    // ==================== الإحصائيات ====================
    case 'get_stats':
        $stats = [];
        
        // عدد المستخدمين
        $result = $db->query("SELECT COUNT(*) as total FROM users");
        $stats['total_users'] = $result->fetch_assoc()['total'];
        
        // عدد الشركات
        $result = $db->query("SELECT COUNT(*) as total FROM employers");
        $stats['total_companies'] = $result->fetch_assoc()['total'];
        
        // عدد الوظائف
        $result = $db->query("SELECT COUNT(*) as total FROM jobs");
        $stats['total_jobs'] = $result->fetch_assoc()['total'];
        
        // عدد الوظائف النشطة
        $result = $db->query("SELECT COUNT(*) as total FROM jobs WHERE status = 'active'");
        $stats['active_jobs'] = $result->fetch_assoc()['total'];
        
        // عدد الطلبات
        $result = $db->query("SELECT COUNT(*) as total FROM job_applications");
        $stats['total_applications'] = $result->fetch_assoc()['total'];
        
        // المستخدمين الجدد هذا الأسبوع
        $result = $db->query("SELECT COUNT(*) as total FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
        $stats['new_users_week'] = $result->fetch_assoc()['total'];
        
        // الشركات في انتظار التحقق
        $result = $db->query("SELECT COUNT(*) as total FROM employers WHERE verification_status = 'pending'");
        $stats['pending_companies'] = $result->fetch_assoc()['total'];
        
        // الوظائف في انتظار الموافقة
        $result = $db->query("SELECT COUNT(*) as total FROM jobs WHERE status = 'pending'");
        $stats['pending_jobs'] = $result->fetch_assoc()['total'];
        
        Response::success('تم جلب الإحصائيات', $stats);
        break;

    // ==================== السجلات ====================
    case 'get_logs':
        $page = (int)($_GET['page'] ?? 1);
        $limit = 50;
        $offset = ($page - 1) * $limit;
        
        // جلب آخر التسجيلات والأنشطة
        $query = "
            (SELECT 'user_registered' as action_type, u.id as ref_id, u.full_name as title, 
             u.email as description, u.created_at as action_date
             FROM users u
             ORDER BY u.created_at DESC LIMIT 20)
            UNION ALL
            (SELECT 'job_posted' as action_type, j.id as ref_id, j.job_title_ar as title,
             e.company_name as description, j.posted_date as action_date
             FROM jobs j
             INNER JOIN employers e ON j.employer_id = e.id
             ORDER BY j.posted_date DESC LIMIT 20)
            UNION ALL
            (SELECT 'application_submitted' as action_type, ja.id as ref_id, j.job_title_ar as title,
             CONCAT(u.full_name, ' - ', e.company_name) as description, ja.applied_date as action_date
             FROM job_applications ja
             INNER JOIN jobs j ON ja.job_id = j.id
             INNER JOIN job_seekers js ON ja.job_seeker_id = js.id
             INNER JOIN users u ON js.user_id = u.id
             INNER JOIN employers e ON ja.employer_id = e.id
             ORDER BY ja.applied_date DESC LIMIT 20)
            ORDER BY action_date DESC
            LIMIT $offset, $limit
        ";
        
        $result = $db->query($query);
        $logs = $result->fetch_all(MYSQLI_ASSOC);
        
        Response::success('تم جلب السجلات', ['logs' => $logs]);
        break;

    default:
        Response::error('إجراء غير صحيح', null, 404);
}
?>
