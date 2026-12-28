<?php
require_once(__DIR__ . '/../config.php');
require_once(__DIR__ . '/lib.php');

amto_auto_sync_from_tatc_cookie();
require_login();
amto_ensure_tables();

// [SEC-Hardening] APP-05 / DP-04: HTTP Security Headers
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: private, no-store, no-cache, must-revalidate');

$context = context_system::instance();
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/amto/repository.php'));
$PAGE->set_pagelayout('standard');
$PAGE->set_title('TATC Portal – Kelas & Silabus Materi Pelatihan AMTO');
$PAGE->set_heading('Kelas & Silabus Materi Pelatihan');

$role = amto_current_role();
$rbac_role = amto_current_rbac_role();
$can_manage = in_array($rbac_role, ['admin', 'trainingmanager', 'instructor', 'assessor'], true);
$can_delete_class = in_array($rbac_role, ['admin', 'trainingmanager'], true);
$can_take_attendance = in_array($rbac_role, ['instructor', 'trainingmanager', 'admin'], true);

$action = optional_param('action', '', PARAM_ALPHANUMEXT);
$class_id = optional_param('class_id', 0, PARAM_INT);
$cat_filter = optional_param('cat', 'all', PARAM_TEXT);
$msg = optional_param('msg', '', PARAM_TEXT);
$notice_msg = $msg !== '' ? s($msg) : '';
$notice_type = 'success';

// Helper to handle secure repository file upload with MIME validation & SHA-256 Checksum (DP-06, DP-09, APP-06)
function amto_save_repo_file(string $modcode): array {
    if (empty($_FILES['repo_file']['name'])) {
        return ['path' => '', 'size' => '', 'hash' => '', 'error' => ''];
    }
    if ($_FILES['repo_file']['error'] !== UPLOAD_ERR_OK) {
        return ['path' => '', 'size' => '', 'hash' => '', 'error' => 'File gagal diunggah (pastikan ukuran video tidak melebihi 2 GB).'];
    }
    $allowed_ext = ['pdf', 'ppt', 'pptx', 'doc', 'docx', 'mp4', 'webm', 'mov', 'm4v', 'ogg', 'ogv', 'zip', 'png', 'jpg', 'jpeg'];
    $allowed_mimes = [
        'application/pdf',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'video/mp4',
        'application/mp4',
        'video/webm',
        'video/ogg',
        'video/quicktime',
        'video/x-m4v',
        'application/zip',
        'application/x-zip-compressed',
        'image/png',
        'image/jpeg',
    ];
    $orig_name = basename((string)$_FILES['repo_file']['name']);
    $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed_ext, true)) {
        return ['path' => '', 'size' => '', 'hash' => '', 'error' => 'Format file tidak didukung. Gunakan PDF, PPT, DOC, Gambar, atau Video (MP4/WebM/MOV/M4V/OGG).'];
    }
    $bytes = (int)$_FILES['repo_file']['size'];
    $is_vid_ext = in_array($ext, ['mp4', 'webm', 'mov', 'm4v', 'ogg', 'ogv'], true);
    $max_bytes = $is_vid_ext ? (2 * 1024 * 1024 * 1024) : (50 * 1024 * 1024);
    if ($bytes <= 0 || $bytes > $max_bytes) {
        $limit_lbl = $is_vid_ext ? '2 GB' : '50 MB';
        return ['path' => '', 'size' => '', 'hash' => '', 'error' => 'Ukuran file melebihi batas maksimal (' . $limit_lbl . ').'];
    }
    $tmp_path = $_FILES['repo_file']['tmp_name'];
    if (!is_uploaded_file($tmp_path)) {
        return ['path' => '', 'size' => '', 'hash' => '', 'error' => 'Upload file tidak valid.'];
    }
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $real_mime = $finfo ? finfo_file($finfo, $tmp_path) : '';
        if ($finfo) {
            finfo_close($finfo);
        }
        if (!in_array($real_mime, $allowed_mimes, true)) {
            return ['path' => '', 'size' => '', 'hash' => '', 'error' => 'Tipe MIME file (' . s($real_mime) . ') ditolak oleh validasi keamanan (DP-06).'];
        }
    }
    $upload_dir = __DIR__ . '/repository_files';
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0750, true);
    }
    $clean_code = preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($modcode));
    $safe_name = $clean_code . '_' . time() . '.' . $ext;
    $dest = $upload_dir . '/' . $safe_name;
    if (move_uploaded_file($tmp_path, $dest)) {
        $size_kb = round($bytes / 1024, 1);
        if ($bytes >= 1024 * 1024 * 1024) {
            $size_str = round($bytes / (1024 * 1024 * 1024), 2) . ' GB';
        } else if ($size_kb >= 1024) {
            $size_str = round($size_kb / 1024, 2) . ' MB';
        } else {
            $size_str = $size_kb . ' KB';
        }
        $sha256 = hash_file('sha256', $dest) ?: '';
        return ['path' => '/amto/repository_files/' . $safe_name, 'size' => $size_str, 'hash' => $sha256, 'error' => ''];
    }
    return ['path' => '', 'size' => '', 'hash' => '', 'error' => 'Gagal menyimpan file ke direktori server.'];
}

function amto_is_video_file(string $path): bool {
    if ($path === '') {
        return false;
    }
    $ext = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));
    return in_array($ext, ['mp4', 'webm', 'mov', 'm4v', 'ogg', 'ogv'], true);
}

function amto_sanitize_video_url(string $raw): string {
    $url = trim($raw);
    if ($url === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $url)) {
        return '';
    }
    $validated = filter_var($url, FILTER_VALIDATE_URL);
    return $validated ? $validated : '';
}

function amto_parse_video_embed(string $url): array {
    $url = amto_sanitize_video_url($url);
    if ($url === '') {
        return ['type' => 'none', 'src' => ''];
    }
    // YouTube (watch?v=, youtu.be/, embed/, shorts/)
    if (preg_match('#(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})#i', $url, $m)) {
        return ['type' => 'iframe', 'src' => 'https://www.youtube.com/embed/' . $m[1], 'provider' => 'YouTube'];
    }
    // Google Drive (/file/d/{ID})
    if (preg_match('#drive\.google\.com/file/d/([A-Za-z0-9_-]+)#i', $url, $m)) {
        return ['type' => 'iframe', 'src' => 'https://drive.google.com/file/d/' . $m[1] . '/preview', 'provider' => 'Google Drive'];
    }
    // Vimeo
    if (preg_match('#vimeo\.com/(?:video/)?(\d+)#i', $url, $m)) {
        return ['type' => 'iframe', 'src' => 'https://player.vimeo.com/video/' . $m[1], 'provider' => 'Vimeo'];
    }
    // Direct HTML5 video URL
    if (amto_is_video_file($url)) {
        return ['type' => 'html5', 'src' => $url, 'provider' => 'Video Direct'];
    }
    return ['type' => 'link', 'src' => $url, 'provider' => 'Tautan Video'];
}

// [SEC-Hardening] SCP-06/SCP-07 & LOG-03: Tolak & catat upaya POST dari role Read-Only Audit / non-pengelola
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$can_manage) {
    if (function_exists('amto_log_audit_event')) {
        amto_log_audit_event(
            'UNAUTHORIZED_REPO_POST',
            'amto_repository',
            $class_id,
            "action={$action}, role={$rbac_role}",
            "Blocked unauthorized POST action ({$action}) on repository.php by " . fullname($USER) . " ({$rbac_role})"
        );
    }
    http_response_code(403);
    $notice_msg = 'Akses ditolak (403): Role Anda tidak memiliki izin untuk mengubah silabus atau presensi.';
    $notice_type = 'error';
}

// Handle POST Actions (Teacher / Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_manage) {
    require_sesskey();

    // Hapus kelas dari daftar: soft-delete / void agar jejak audit tetap ada (SEC-05)
    if ($action === 'delete_class') {
        if (!$can_delete_class) {
            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event(
                    'UNAUTHORIZED_CLASS_DELETE',
                    'amto_schedules',
                    $class_id,
                    "role={$rbac_role}",
                    "Blocked class delete attempt by " . fullname($USER) . " ({$rbac_role})"
                );
            }
            http_response_code(403);
            $notice_msg = 'Akses ditolak (403): Hanya Admin atau Training Manager yang dapat menghapus kelas.';
            $notice_type = 'error';
            $action = '';
        } else {
            $sched_id = required_param('sched_id', PARAM_INT);
            $sched = $DB->get_record('amto_schedules', ['id' => $sched_id]);
            if (!$sched || in_array(strtolower((string)$sched->status), ['void', 'voided'], true)) {
                $m = 'Kelas tidak ditemukan atau sudah dihapus.';
                header('Location: /amto/repository.php?msg=' . urlencode($m));
                exit;
            }
            $sched->status = 'Voided';
            $DB->update_record('amto_schedules', $sched);
            if (function_exists('amto_sync_cross_db')) {
                amto_sync_cross_db(true);
            }
            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event(
                    'SCHEDULE_VOID',
                    'amto_schedules',
                    $sched_id,
                    'status=Voided',
                    'Class voided from repository card menu by ' . fullname($USER)
                );
            }
            $m = 'Kelas ' . $sched->program_name . ' (' . $sched->batch_code . ') berhasil dihapus dari daftar.';
            header('Location: /amto/repository.php?msg=' . urlencode($m));
            exit;
        }
    }

    // 1. TAHAP 1: Buat Wadah Bab Baru (Simpel: Urutan Bab + Judul Topik Bab + Deskripsi Singkat)
    if ($action === 'create_chapter') {
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $batch_code = trim(optional_param('batch_code', '', PARAM_TEXT));
        $chapter_no = trim(optional_param('chapter_no', 'Bab 1', PARAM_TEXT));
        $title = trim(optional_param('title', '', PARAM_TEXT));
        $description = trim(optional_param('description', '', PARAM_TEXT));

        if ($title !== '') {
            $ch = new stdClass();
            $ch->schedule_id = $target_class_id;
            $ch->batch_code  = $batch_code;
            $ch->chapter_no  = $chapter_no ?: 'Bab 1';
            $ch->title       = $title;
            $ch->description = $description;
            $ch->status      = 'Active';
            $ch->timecreated = time();
            $new_cid = $DB->insert_record('amto_chapters', $ch);

            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event('CHAPTER_CREATE', 'amto_chapters', (int)$new_cid, "chapter={$ch->chapter_no}, title={$ch->title}", "Created syllabus chapter in batch {$batch_code}");
            }
            $m = "{$ch->chapter_no}: {$ch->title} berhasil dibuat. Sekarang Anda dapat menambahkan Materi atau Ujian di dalam {$ch->chapter_no}.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 2. Edit Wadah Bab
    if ($action === 'edit_chapter') {
        $chapter_id = required_param('chapter_id', PARAM_INT);
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $ch = $DB->get_record('amto_chapters', ['id' => $chapter_id]);
        if ($ch) {
            $old_cno = $ch->chapter_no;
            $ch->chapter_no  = trim(optional_param('chapter_no', $ch->chapter_no, PARAM_TEXT));
            $ch->title       = trim(optional_param('title', $ch->title, PARAM_TEXT));
            $ch->description = trim(optional_param('description', (string)$ch->description, PARAM_TEXT));
            $DB->update_record('amto_chapters', $ch);

            // Sync chapter_no on child materials and exams
            $DB->execute("UPDATE {amto_repository} SET chapter_no = ? WHERE chapter_id = ?", [$ch->chapter_no, $chapter_id]);
            $DB->execute("UPDATE {amto_exams} SET chapter_no = ? WHERE chapter_id = ?", [$ch->chapter_no, $chapter_id]);

            $m = "Data {$ch->chapter_no} ({$ch->title}) berhasil diperbarui.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 3. Hapus Wadah Bab (SEC-05 Soft-Delete / Void)
    if ($action === 'delete_chapter') {
        $chapter_id = required_param('chapter_id', PARAM_INT);
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $ch = $DB->get_record('amto_chapters', ['id' => $chapter_id]);
        if ($ch) {
            $ch->status = 'Voided';
            $DB->update_record('amto_chapters', $ch);
            $DB->execute("UPDATE {amto_repository} SET status = 'Voided' WHERE chapter_id = ?", [$chapter_id]);
            $DB->execute("UPDATE {amto_exams} SET status = 'Voided' WHERE chapter_id = ?", [$chapter_id]);
            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event('CHAPTER_VOID', 'amto_chapters', (int)$chapter_id, "chapter={$ch->chapter_no}, status=Voided", "Voided syllabus chapter {$ch->chapter_no} ({$ch->title}) by " . fullname($USER) . " (SEC-05 Soft-Delete)");
            }
            $m = "{$ch->chapter_no} ({$ch->title}) beserta isinya telah dinonaktifkan (Voided - SEC-05) dari silabus kelas.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 4. TAHAP 2A: Tambah Materi (Dokumen / Slide / Video Pembelajaran) ke Dalam Bab Tertentu
    if ($action === 'add_material_to_chapter') {
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $chapter_id = required_param('chapter_id', PARAM_INT);
        $chapter_no = trim(optional_param('chapter_no', 'Bab 1', PARAM_TEXT));
        $batch_code = trim(optional_param('batch_code', 'Semua Batch', PARAM_TEXT));
        $category_type = trim(optional_param('category_type', 'Basic License', PARAM_TEXT));
        $title = trim(optional_param('title', '', PARAM_TEXT));
        $module_code = strtoupper(trim(optional_param('module_code', '', PARAM_TEXT)));
        $file_type = trim(optional_param('file_type', 'PDF Training Manual', PARAM_TEXT));
        $video_url = amto_sanitize_video_url(optional_param('video_url', '', PARAM_RAW_TRIMMED));
        $description = trim(optional_param('description', '', PARAM_TEXT));

        if ($module_code === '') {
            $module_code = 'MAT-' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $chapter_no));
        }

        if ($title !== '') {
            $upload_res = amto_save_repo_file($module_code);
            if (!empty($upload_res['error'])) {
                $notice_msg = $upload_res['error'];
                $notice_type = 'danger';
            } else {
                if (($upload_res['path'] !== '' && amto_is_video_file($upload_res['path'])) || $video_url !== '') {
                    if (stripos($file_type, 'Video') === false) {
                        $file_type = 'Video Pembelajaran';
                    }
                }
                $rec = new stdClass();
                $rec->module_code    = $module_code;
                $rec->title          = $title;
                $rec->category_type  = $category_type;
                $rec->batch_code     = $batch_code;
                $rec->chapter_id     = $chapter_id;
                $rec->chapter_no     = $chapter_no;
                $rec->file_type      = $file_type;
                $rec->file_path      = $upload_res['path'];
                $rec->video_url      = $video_url;
                $rec->file_size      = $upload_res['size'] ?: ($video_url !== '' ? 'Video Streaming' : 'Materi Digital');
                $rec->file_hash      = $upload_res['hash'] ?? '';
                $rec->doc_version    = 'Rev. 01 - 2026';
                $rec->description    = $description;
                $rec->has_assessment = 'Tidak Ada Assessment';
                $rec->uploaded_by    = $USER->id;
                $rec->uploader_name  = fullname($USER);
                $rec->status         = 'Published';
                $rec->timecreated    = time();

                $new_mod_id = $DB->insert_record('amto_repository', $rec);
                if (function_exists('amto_sync_cross_db')) {
                    amto_sync_cross_db(true);
                }
                $m = "Materi \"{$title}\" berhasil ditambahkan ke dalam {$chapter_no}.";
                header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
                exit;
            }
        }
    }

    // 5. Edit Materi di Dalam Bab
    if ($action === 'edit_material') {
        $mod_id = required_param('mod_id', PARAM_INT);
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $mod = $DB->get_record('amto_repository', ['id' => $mod_id]);
        if ($mod) {
            $mod->title       = trim(optional_param('title', $mod->title, PARAM_TEXT));
            $mod->module_code = strtoupper(trim(optional_param('module_code', $mod->module_code, PARAM_TEXT)));
            $mod->file_type   = trim(optional_param('file_type', $mod->file_type, PARAM_TEXT));
            $mod->description = trim(optional_param('description', (string)$mod->description, PARAM_TEXT));
            $raw_vurl         = optional_param('video_url', null, PARAM_RAW_TRIMMED);
            if ($raw_vurl !== null) {
                $mod->video_url = amto_sanitize_video_url($raw_vurl);
            }
            $upload_res = amto_save_repo_file($mod->module_code ?: 'mat');
            if (!empty($upload_res['error'])) {
                $notice_msg = $upload_res['error'];
                $notice_type = 'danger';
            } else {
                if ($upload_res['path'] !== '') {
                    $mod->file_path = $upload_res['path'];
                    $mod->file_size = $upload_res['size'];
                    $mod->file_hash = $upload_res['hash'];
                } else if (!empty($mod->video_url) && empty($mod->file_path)) {
                    $mod->file_size = 'Video Streaming';
                }
                $DB->update_record('amto_repository', $mod);
                $m = "Materi \"{$mod->title}\" berhasil diperbarui.";
                header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
                exit;
            }
        }
    }

    // 6. Hapus Materi dari Bab (SEC-05 Soft-Delete / Void)
    if ($action === 'delete_module') {
        $mod_id = required_param('mod_id', PARAM_INT);
        $target_class_id = optional_param('target_class_id', 0, PARAM_INT);
        $mod = $DB->get_record('amto_repository', ['id' => $mod_id]);
        if ($mod) {
            $mod->status = 'Voided';
            $DB->update_record('amto_repository', $mod);
            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event('REPO_MODULE_VOID', 'amto_repository', (int)$mod_id, "module_code={$mod->module_code}, status=Voided", "Voided repository material [{$mod->module_code}] {$mod->title} by " . fullname($USER) . " (SEC-05 Soft-Delete)");
            }
            $m = "Materi \"{$mod->title}\" telah dinonaktifkan (Voided - SEC-05) dari {$mod->chapter_no}.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 7. TAHAP 2B: Buat Ujian / Assessment di Dalam Bab Tertentu
    if ($action === 'add_exam_to_chapter') {
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $chapter_id = required_param('chapter_id', PARAM_INT);
        $chapter_no = trim(optional_param('chapter_no', 'Bab 1', PARAM_TEXT));
        $batch_code = trim(optional_param('batch_code', '', PARAM_TEXT));
        $category_type = trim(optional_param('category_type', 'Basic License', PARAM_TEXT));
        $title = trim(optional_param('title', '', PARAM_TEXT));
        $exam_code = strtoupper(trim(optional_param('exam_code', '', PARAM_TEXT)));
        $exam_type = trim(optional_param('exam_type', 'Written CBT (Multiple Choice)', PARAM_TEXT));
        $duration_mins = max(15, optional_param('duration_mins', 60, PARAM_INT));
        $passing_grade = max(50, min(100, optional_param('passing_grade', 75, PARAM_INT)));
        $exam_date = amto_normalize_exam_deadline(trim(optional_param('exam_date', date('Y-m-d\T23:59', strtotime('+7 days')), PARAM_TEXT)));

        if ($exam_code === '') {
            $exam_code = 'CBT-' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $chapter_no)) . '-' . rand(10, 99);
        }

        if ($title !== '') {
            $e = new stdClass();
            $e->exam_code     = $exam_code;
            $e->title         = $title;
            $e->category_type = $category_type;
            $e->batch_code    = $batch_code;
            $e->chapter_id    = $chapter_id;
            $e->chapter_no    = $chapter_no;
            $e->exam_type     = $exam_type;
            $e->passing_grade = $passing_grade;
            $e->duration_mins = $duration_mins;
            $e->exam_date     = $exam_date;
            $e->allow_late    = amto_read_allow_late();
            $e->assessor_name = fullname($USER);
            $e->status        = 'Active';
            $e->timecreated   = time();

            $eid = $DB->insert_record('amto_exams', $e);
            if (function_exists('amto_sync_cross_db')) {
                amto_sync_cross_db(true);
            }
            $m = "Quiz / Ujian \"[{$e->exam_code}] {$e->title}\" berhasil dibuat di {$chapter_no}. Klik tombol '+ Kelola Soal & Gambar' pada ujian tersebut untuk menambahkan soal Pilihan Ganda / Essay.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 7b. TAHAP 2C: Buat Assignment (Penugasan) Lengkap dengan Deadline di Dalam Bab
    if ($action === 'add_assignment_to_chapter') {
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $chapter_id = required_param('chapter_id', PARAM_INT);
        $chapter_no = trim(optional_param('chapter_no', 'Bab 1', PARAM_TEXT));
        $batch_code = trim(optional_param('batch_code', '', PARAM_TEXT));
        $title = trim(optional_param('title', '', PARAM_TEXT));
        $description = trim(optional_param('description', '', PARAM_TEXT));
        $deadline_at = trim(optional_param('deadline_at', date('Y-m-d\TH:i', strtotime('+7 days')), PARAM_TEXT));
        $passing_grade = max(50, min(100, optional_param('passing_grade', 75, PARAM_INT)));

        if ($title !== '') {
            $upload_res = amto_save_repo_file('assign_' . $chapter_id);
            $a = new stdClass();
            $a->schedule_id     = $target_class_id;
            $a->batch_code      = $batch_code;
            $a->chapter_id      = $chapter_id;
            $a->chapter_no      = $chapter_no;
            $a->title           = $title;
            $a->description     = $description;
            $a->attachment_path = $upload_res['path'];
            $a->deadline_at     = str_replace('T', ' ', $deadline_at);
            $a->allow_late      = amto_read_allow_late();
            $a->passing_grade   = $passing_grade;
            $a->created_by      = fullname($USER);
            $a->status          = 'Active';
            $a->timecreated     = time();
            $DB->insert_record('amto_assignments', $a);

            $m = "Assignment (Penugasan) \"{$title}\" dengan Deadline {$a->deadline_at} berhasil ditambahkan ke {$chapter_no}.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 7c. Edit Assignment & Deadline di Dalam Bab
    if ($action === 'edit_assignment') {
        $assign_id = required_param('assign_id', PARAM_INT);
        $target_class_id = required_param('target_class_id', PARAM_INT);
        $a = $DB->get_record('amto_assignments', ['id' => $assign_id]);
        if ($a) {
            $a->title         = trim(optional_param('title', $a->title, PARAM_TEXT));
            $a->description   = trim(optional_param('description', (string)$a->description, PARAM_TEXT));
            $raw_dl           = trim(optional_param('deadline_at', $a->deadline_at, PARAM_TEXT));
            $a->deadline_at   = str_replace('T', ' ', $raw_dl);
            $a->allow_late    = amto_read_allow_late();
            $a->passing_grade = max(50, min(100, optional_param('passing_grade', (int)$a->passing_grade, PARAM_INT)));
            $upload_res = amto_save_repo_file('assign_' . $assign_id);
            if ($upload_res['path'] !== '') {
                $a->attachment_path = $upload_res['path'];
            }
            $DB->update_record('amto_assignments', $a);
            $m = "Assignment \"{$a->title}\" & Deadline ({$a->deadline_at}) berhasil diperbarui.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 7d. Nonaktifkan Assignment dari Bab (SEC-05 Soft-Delete / Void — dilarang hard-delete histori pengumpulan peserta)
    if ($action === 'delete_assignment') {
        $assign_id = required_param('assign_id', PARAM_INT);
        $target_class_id = optional_param('target_class_id', 0, PARAM_INT);
        $a = $DB->get_record('amto_assignments', ['id' => $assign_id]);
        if ($a) {
            $a->status = 'Voided';
            $DB->update_record('amto_assignments', $a);
            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event('ASSIGNMENT_VOID', 'amto_assignments', (int)$assign_id, 'status=Voided', "Assignment [{$a->title}] voided by " . fullname($USER) . " (SEC-05 Soft-Delete)");
            }
            $m = "Assignment \"{$a->title}\" telah dinonaktifkan (Voided - SEC-05) tanpa menghapus histori pengumpulan peserta.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 8. Nonaktifkan Ujian dari Bab (SEC-05 Soft-Delete / Void — dilarang hard-delete nilai ujian & record ujian lintas DB)
    if ($action === 'delete_exam') {
        $exam_id = required_param('exam_id', PARAM_INT);
        $target_class_id = optional_param('target_class_id', 0, PARAM_INT);
        $ex = $DB->get_record('amto_exams', ['id' => $exam_id]);
        if ($ex) {
            $ex->status = 'Voided';
            $DB->update_record('amto_exams', $ex);
            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event('EXAM_VOID', 'amto_exams', (int)$exam_id, "exam_code={$ex->exam_code}, status=Voided", "Exam [{$ex->exam_code}] {$ex->title} voided by " . fullname($USER) . " (SEC-05 Soft-Delete)");
            }
            $m = "Ujian [{$ex->exam_code}] {$ex->title} telah dinonaktifkan (Voided - SEC-05) dengan tetap menyimpan jejak audit nilai peserta.";
            header('Location: /amto/repository.php?class_id=' . $target_class_id . '&msg=' . urlencode($m));
            exit;
        }
    }

    // 9. Simpan Presensi Kehadiran Kelas per Pertemuan 1-100 (Khusus Pengajar / Training Manager / Admin: Hadir, Sakit, Alpa)
    if ($action === 'save_attendance') {
        $target_class_id = required_param('target_class_id', PARAM_INT);
        if (!$can_take_attendance) {
            if (function_exists('amto_log_audit_event')) {
                amto_log_audit_event(
                    'UNAUTHORIZED_ATTENDANCE_ATTEMPT',
                    'amto_attendance',
                    $target_class_id,
                    "role={$rbac_role}",
                    "Blocked unauthorized attendance submission by " . fullname($USER) . " ({$rbac_role})"
                );
            }
            http_response_code(403);
            $notice_msg = 'Akses ditolak (403): Hanya Instruktur, Training Manager, atau Admin yang diizinkan mencatat presensi.';
            $notice_type = 'error';
        } else {
            // Validasi jadwal aktif di database agar batch_code bersifat otoritatif (APP-03 / SCP-02)
            $sched_row = $DB->get_record('amto_schedules', ['id' => $target_class_id]);
            if (!$sched_row || in_array(strtolower((string)$sched_row->status), ['void', 'voided'], true)) {
                http_response_code(404);
                $notice_msg = 'Jadwal kelas tidak ditemukan atau sudah berstatus Void.';
                $notice_type = 'error';
            } else {
                $batch_code = (string)$sched_row->batch_code;
                $raw_meet_no = optional_param('meeting_no', 1, PARAM_INT);
                $meeting_no = max(1, min(100, (int)$raw_meet_no));
                $meeting_label = 'Pertemuan ' . $meeting_no;

                $raw_date = trim(optional_param('session_date', date('Y-m-d'), PARAM_TEXT));
                $session_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_date) ? $raw_date : date('Y-m-d');

                $allowed_modes = ['Tatap Muka (Teori)', 'Tatap Muka (Praktik)', 'Sesi Online'];
                $raw_mode = trim(optional_param('session_mode', 'Tatap Muka (Teori)', PARAM_TEXT));
                $session_mode = in_array($raw_mode, $allowed_modes, true) ? $raw_mode : 'Tatap Muka (Teori)';

                $session_notes = trim(optional_param('session_notes', '', PARAM_TEXT));

                $statuses = isset($_POST['att_status']) && is_array($_POST['att_status']) ? $_POST['att_status'] : [];
                $usernames = isset($_POST['att_username']) && is_array($_POST['att_username']) ? $_POST['att_username'] : [];
                $fullnames = isset($_POST['att_fullname']) && is_array($_POST['att_fullname']) ? $_POST['att_fullname'] : [];

                $allowed_att = ['Hadir', 'Sakit', 'Alpa'];
                $saved_cnt = 0;
                $att_summary = ['Hadir' => 0, 'Sakit' => 0, 'Alpa' => 0];
                foreach ($statuses as $uid_key => $raw_st) {
                    $uid = (int)$uid_key;
                    $st_clean = in_array($raw_st, $allowed_att, true) ? $raw_st : 'Hadir';
                    $uname_val = isset($usernames[$uid_key]) ? clean_param($usernames[$uid_key], PARAM_TEXT) : 'peserta';
                    $fname_val = isset($fullnames[$uid_key]) ? clean_param($fullnames[$uid_key], PARAM_TEXT) : 'Peserta';

                    // Verifikasi identitas peserta dari DB (mencegah spoofing att_username/att_fullname dari client)
                    if ($uid > 0) {
                        $u_rec = $DB->get_record('user', ['id' => $uid, 'deleted' => 0], 'id, username, firstname, lastname');
                        if ($u_rec) {
                            $uname_val = (string)$u_rec->username;
                            $fname_val = trim(fullname($u_rec)) ?: $uname_val;
                        }
                    }

                    $existing_att = $DB->get_record_select(
                        'amto_attendance',
                        'schedule_id = :sid AND meeting_no = :mno AND (userid = :uid OR LOWER(username) = LOWER(:un))',
                        ['sid' => $target_class_id, 'mno' => $meeting_no, 'uid' => $uid, 'un' => $uname_val],
                        '*',
                        IGNORE_MULTIPLE
                    );
                    if ($existing_att) {
                        $existing_att->batch_code    = $batch_code;
                        $existing_att->meeting_no    = $meeting_no;
                        $existing_att->chapter_no    = $meeting_label;
                        $existing_att->session_date  = $session_date;
                        $existing_att->session_mode  = $session_mode;
                        $existing_att->session_notes = $session_notes;
                        $existing_att->session_topic = $session_notes;
                        $existing_att->status        = $st_clean;
                        $existing_att->recorded_by   = fullname($USER);
                        $existing_att->timemodified  = time();
                        $DB->update_record('amto_attendance', $existing_att);
                    } else {
                        $na = new stdClass();
                        $na->schedule_id   = $target_class_id;
                        $na->batch_code    = $batch_code;
                        $na->meeting_no    = $meeting_no;
                        $na->chapter_no    = $meeting_label;
                        $na->session_date  = $session_date;
                        $na->session_mode  = $session_mode;
                        $na->session_notes = $session_notes;
                        $na->session_topic = $session_notes;
                        $na->userid        = $uid;
                        $na->username      = $uname_val;
                        $na->fullname      = $fname_val;
                        $na->status        = $st_clean;
                        $na->recorded_by   = fullname($USER);
                        $na->timemodified  = time();
                        $DB->insert_record('amto_attendance', $na);
                    }
                    $att_summary[$st_clean]++;
                    $saved_cnt++;
                }
                if (function_exists('amto_log_audit_event')) {
                    amto_log_audit_event(
                        'ATTENDANCE_RECORDED',
                        'amto_attendance',
                        $target_class_id,
                        "batch={$batch_code}, meeting={$meeting_label}, date={$session_date}, mode={$session_mode}, total={$saved_cnt} (Hadir={$att_summary['Hadir']}, Sakit={$att_summary['Sakit']}, Alpa={$att_summary['Alpa']})",
                        "Recorded class attendance for {$batch_code} ({$meeting_label} - {$session_mode}) on {$session_date} by " . fullname($USER) . " ({$rbac_role})"
                    );
                }
                $m = "Presensi {$meeting_label} ({$session_mode} • Tanggal: {$session_date}) berhasil disimpan.";
                header('Location: /amto/repository.php?class_id=' . $target_class_id . '&att_meet=' . $meeting_no . '&msg=' . urlencode($m) . '#jadwalPresensiSection');
                exit;
            }
        }
    }
}

$raw_schedules = $DB->get_records('amto_schedules', null, 'id DESC');
$schedules = [];
foreach ($raw_schedules as $sc) {
    if (in_array(strtolower((string)$sc->status), ['void', 'voided'], true)) {
        continue;
    }
    $schedules[$sc->id] = $sc;
}

$raw_chapters = $DB->get_records('amto_chapters', null, 'id ASC');
$all_chapters = [];
foreach ($raw_chapters as $rc) {
    if (in_array(strtolower((string)$rc->status), ['void', 'voided'], true)) {
        continue;
    }
    $all_chapters[$rc->id] = $rc;
}

$raw_modules = $DB->get_records('amto_repository', null, 'id ASC');
$all_modules = [];
foreach ($raw_modules as $rm) {
    if (in_array(strtolower((string)$rm->status), ['void', 'voided'], true)) {
        continue;
    }
    $all_modules[] = $rm;
}

$raw_exams = $DB->get_records('amto_exams', null, 'id ASC');
$all_exams = [];
foreach ($raw_exams as $re) {
    if (in_array(strtolower((string)$re->status), ['void', 'voided'], true)) {
        continue;
    }
    $all_exams[] = $re;
}

$raw_assignments = $DB->get_records('amto_assignments', null, 'id ASC');
$all_assignments = [];
foreach ($raw_assignments as $ra) {
    if (in_array(strtolower((string)$ra->status), ['void', 'voided'], true)) {
        continue;
    }
    $all_assignments[] = $ra;
}

$selected_class = ($class_id > 0 && isset($schedules[$class_id])) ? $schedules[$class_id] : null;

// Auto-enroll active LMS student into the class when they open/enter the class syllabus
if ($selected_class && $role === 'student' && isloggedin() && !isguestuser()) {
    $already_in_class = $DB->get_record_select(
        'amto_registrations',
        'schedule_id = :sid AND (userid = :uid OR LOWER(username) = LOWER(:uname) OR LOWER(email) = LOWER(:uemail)) AND LOWER(status) NOT IN (\'void\', \'voided\')',
        ['sid' => $selected_class->id, 'uid' => $USER->id, 'uname' => $USER->username, 'uemail' => $USER->email],
        '*',
        IGNORE_MULTIPLE
    );
    if (!$already_in_class) {
        $general_reg = $DB->get_record_select(
            'amto_registrations',
            'schedule_id = 0 AND (userid = :uid OR LOWER(username) = LOWER(:uname) OR LOWER(email) = LOWER(:uemail)) AND LOWER(status) NOT IN (\'void\', \'voided\')',
            ['uid' => $USER->id, 'uname' => $USER->username, 'uemail' => $USER->email],
            '*',
            IGNORE_MULTIPLE
        );
        if ($general_reg) {
            $general_reg->schedule_id = (int)$selected_class->id;
            $general_reg->program_name = $selected_class->batch_code . ' – ' . $selected_class->program_name;
            $general_reg->timemodified = time();
            $DB->update_record('amto_registrations', $general_reg);
        }
    }
}

// Auto-migrate any orphaned materials in this class into a Wadah Bab (mdl_amto_chapters) if not linked yet
if ($selected_class) {
    foreach ($all_modules as $m) {
        if (strcasecmp(trim($m->batch_code), trim($selected_class->batch_code)) === 0 && empty($m->chapter_id)) {
            $cno = !empty($m->chapter_no) ? trim($m->chapter_no) : 'Bab 1';
            $found_ch = null;
            foreach ($all_chapters as $ech) {
                if ((int)$ech->schedule_id === (int)$selected_class->id && strcasecmp(trim($ech->chapter_no), $cno) === 0) {
                    $found_ch = $ech;
                    break;
                }
            }
            if (!$found_ch) {
                $nc = new stdClass();
                $nc->schedule_id = (int)$selected_class->id;
                $nc->batch_code  = $selected_class->batch_code;
                $nc->chapter_no  = $cno;
                $nc->title       = $m->title ?: $cno;
                $nc->description = $m->description ?: '';
                $nc->status      = 'Active';
                $nc->timecreated = time();
                $nc->id = $DB->insert_record('amto_chapters', $nc);
                $all_chapters[$nc->id] = $nc;
                $found_ch = $nc;
            }
            $m->chapter_id = (int)$found_ch->id;
            $DB->update_record('amto_repository', $m);
        }
    }
}

echo $OUTPUT->header();
echo amto_render_shared_styles();
?>

<style>
.celoe-course-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(330px, 1fr));
    gap: 20px;
    margin-top: 8px;
}
.celoe-course-card {
    position: relative;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    transition: all 0.22s ease;
    box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04);
    text-decoration: none !important;
    color: inherit !important;
}
.celoe-course-card.menu-open {
    overflow: visible;
}
.celoe-course-card-link {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    flex: 1;
    text-decoration: none !important;
    color: inherit !important;
}
.celoe-course-card.has-menu .celoe-card-banner .justify-content-between > .tatc-badge-approved {
    margin-right: 20px;
}
.celoe-card-menu {
    position: absolute;
    top: 16px;
    right: 14px;
    z-index: 6;
}
.celoe-card-menu-btn {
    width: 22px;
    height: 22px;
    border: 0;
    background: transparent;
    color: #ffffff;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    padding: 0;
    line-height: 1;
}
.celoe-card-menu-dropdown {
    display: none;
    position: absolute;
    top: 26px;
    right: 0;
    min-width: 150px;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    box-shadow: 0 12px 24px rgba(15, 23, 42, 0.16);
    padding: 6px;
    z-index: 8;
}
.celoe-card-menu.open .celoe-card-menu-dropdown {
    display: block;
}
.celoe-card-menu-delete {
    width: 100%;
    border: 0;
    background: transparent;
    color: #b91c1c;
    font-size: 13px;
    font-weight: 700;
    text-align: left;
    padding: 8px 10px;
    border-radius: 8px;
    cursor: pointer;
}
.celoe-card-menu-delete:hover {
    background: #fef2f2;
}
.celoe-course-card:hover {
    transform: translateY(-6px);
    box-shadow: 0 12px 30px -4px rgba(15, 23, 42, 0.1);
    border-color: rgba(220, 38, 38, 0.3);
}
.celoe-card-banner {
    background: linear-gradient(135deg, #991b1b 0%, #dc2626 60%, #b91c1c 100%);
    color: #ffffff;
    padding: 18px 20px;
}
.celoe-card-code {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: rgba(255, 255, 255, 0.18);
    border: 1px solid rgba(255, 255, 255, 0.3);
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.03em;
    text-transform: uppercase;
    margin-bottom: 10px;
}
.celoe-card-title {
    font-size: 18px;
    font-weight: 800;
    color: #ffffff;
    margin: 0 0 4px 0;
    line-height: 1.3;
}
.celoe-card-mode {
    font-size: 12px;
    color: rgba(255, 255, 255, 0.88);
    font-weight: 500;
}
.celoe-card-body {
    padding: 18px 20px;
    flex: 1;
}
.celoe-meta-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    font-size: 13px;
    color: #334155;
    margin-bottom: 16px;
}
.celoe-meta-item {
    display: flex;
    align-items: center;
    gap: 8px;
}
.celoe-syllabus-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    padding-top: 12px;
    border-top: 1px solid #f1f5f9;
}
.celoe-card-footer {
    padding: 13px 20px;
    background: #f8fafc;
    border-top: 1px solid #e2e8f0;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.celoe-chapter-card {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 16px;
    margin-bottom: 18px;
    overflow: hidden;
    box-shadow: 0 4px 12px rgba(15, 23, 42, 0.03);
}
.celoe-chapter-header {
    background: #f8fafc;
    padding: 15px 20px;
    border-bottom: 1px solid #e2e8f0;
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
}
.celoe-chapter-badge {
    background: #b91c1c;
    color: #ffffff;
    font-weight: 800;
    font-size: 12px;
    padding: 5px 12px;
    border-radius: 8px;
    text-transform: uppercase;
    letter-spacing: 0.03em;
}
.celoe-chapter-body {
    padding: 18px 20px;
}
.celoe-item-row {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 13px 16px;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    background: #ffffff;
    margin-bottom: 10px;
}
.celoe-item-row:last-child {
    margin-bottom: 0;
}
.celoe-inline-drawer {
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    border-radius: 12px;
    padding: 16px 18px;
    margin-bottom: 14px;
}

<?php if ($selected_class): ?>
/* === CeLOE LMS TELKOM UNIVERSITY FULL-WIDTH COURSE LAYOUT === */
#page.drawers {
    padding-left: 0 !important;
    padding-right: 0 !important;
    background: #f5f6f8 !important;
}
#page.drawers #topofscroll,
#page.drawers .main-inner,
#page.drawers #region-main-box,
#page.drawers #region-main,
#page.drawers div[role="main"] {
    max-width: 100% !important;
    width: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
}
#page.drawers .drawer-toggles {
    display: none !important;
}
.tatc-wrap.celoe-full-mode {
    max-width: 100% !important;
    width: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
}
.celoe-lms-shell {
    display: flex;
    align-items: flex-start;
    min-height: calc(100vh - 64px);
    background: #f5f6f8;
    position: relative;
}
.celoe-sidebar {
    width: 286px;
    min-width: 286px;
    background: #ffffff;
    border-right: 1px solid #e5e7eb;
    position: sticky;
    top: 60px;
    height: calc(100vh - 60px);
    overflow-y: auto;
    padding: 14px 14px 32px;
    transition: margin-left 0.22s ease;
    z-index: 20;
}
.celoe-sidebar.is-collapsed {
    margin-left: -286px;
}
.celoe-sidebar-open-btn {
    display: none;
    position: fixed;
    left: 0;
    top: 86px;
    z-index: 30;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-left: none;
    border-radius: 0 999px 999px 0;
    padding: 8px 14px 8px 10px;
    box-shadow: 0 4px 14px rgba(15, 23, 42, 0.1);
    font-size: 12.5px;
    font-weight: 700;
    color: #1e293b;
    cursor: pointer;
    align-items: center;
    gap: 6px;
}
.celoe-sidebar-open-btn:hover {
    background: #fef2f2;
    color: #b91c1c;
    border-color: #fca5a5;
}
.celoe-sidebar-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 8px;
    padding: 0 2px;
}
.celoe-icon-btn {
    background: transparent;
    border: none;
    color: #475569;
    width: 30px;
    height: 30px;
    border-radius: 6px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    text-decoration: none !important;
}
.celoe-icon-btn:hover {
    background: #f1f5f9;
    color: #0f172a;
}
.celoe-sidebar-heading {
    font-size: 18px;
    font-weight: 800;
    color: #1e293b;
    margin: 0 4px 14px;
    letter-spacing: -0.01em;
}
.celoe-menu-box {
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    overflow: hidden;
    margin-bottom: 12px;
    background: #ffffff;
}
.celoe-menu-box-head {
    width: 100%;
    border: none;
    padding: 11px 13px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    font-size: 12.5px;
    font-weight: 700;
    text-align: left;
    cursor: pointer;
    background: #f6e4e4;
    color: #6b2121;
    transition: background 0.15s ease;
}
.celoe-menu-box-head:hover {
    background: #efd5d5;
}
.celoe-menu-box-head.is-primary-box {
    background: #c57b7b;
    color: #2b0909;
}
.celoe-menu-box-head.is-primary-box:hover {
    background: #b86b6b;
}
.celoe-menu-box-title {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    flex: 1;
}
.celoe-menu-box-body {
    padding: 8px 10px;
    background: #ffffff;
}
.celoe-nav-link {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 7px 6px;
    border-radius: 6px;
    font-size: 12.5px;
    color: #334155 !important;
    text-decoration: none !important;
    transition: background 0.14s ease, color 0.14s ease;
}
.celoe-nav-link:hover {
    background: #f1f5f9;
    color: #0f172a !important;
}
.celoe-nav-link span.celoe-nav-txt {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.celoe-nav-circle {
    width: 11px;
    height: 11px;
    min-width: 11px;
    border-radius: 50%;
    border: 1.6px solid #64748b;
    display: inline-block;
}
.celoe-nav-link:hover .celoe-nav-circle {
    border-color: #dc2626;
}
.celoe-main-stage {
    flex: 1;
    min-width: 0;
    padding: 22px 32px 48px;
}
.celoe-hero-banner {
    position: relative;
    border-radius: 14px;
    min-height: 224px;
    padding: 20px 28px 26px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    overflow: hidden;
    background-color: #13060a;
    background-image:
        linear-gradient(180deg, rgba(165, 52, 76, 0.24) 0%, rgba(36, 10, 18, 0.80) 62%, #09090b 100%),
        radial-gradient(ellipse at 48% 14%, rgba(218, 88, 114, 0.58) 0%, rgba(118, 32, 52, 0.36) 52%, rgba(12, 6, 10, 0.95) 100%),
        repeating-linear-gradient(90deg, rgba(255, 255, 255, 0.05) 0px, rgba(255, 255, 255, 0.05) 28px, rgba(0, 0, 0, 0.09) 28px, rgba(0, 0, 0, 0.09) 56px),
        repeating-linear-gradient(0deg, rgba(255, 195, 210, 0.05) 0px, rgba(255, 195, 210, 0.05) 28px, rgba(0, 0, 0, 0.10) 28px, rgba(0, 0, 0, 0.10) 56px);
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
}
.celoe-crumb-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
}
.celoe-crumb-pill {
    display: inline-flex;
    align-items: center;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.02em;
    text-transform: uppercase;
}
.celoe-crumb-pill.pill-mint {
    background: #d1fae5;
    color: #065f46;
}
.celoe-crumb-pill.pill-sage {
    background: #ecfccb;
    color: #365314;
}
.celoe-crumb-pill.pill-white {
    background: #ffffff;
    color: #1e293b;
}
.celoe-crumb-sep {
    color: rgba(255, 255, 255, 0.55);
    font-weight: 600;
    font-size: 13px;
}
.celoe-banner-title {
    color: #ffffff !important;
    font-size: 24px;
    font-weight: 800;
    margin: 0;
    letter-spacing: 0.01em;
    line-height: 1.25;
}
.celoe-tabs-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 26px;
    border-bottom: 1px solid #e2e8f0;
    margin: 14px 0 20px;
    padding: 0 6px;
}
.celoe-tab-btn {
    background: transparent;
    border: 1px solid transparent;
    border-radius: 999px;
    padding: 6px 12px;
    font-size: 14px;
    font-weight: 500;
    color: #475569;
    cursor: pointer;
    transition: all 0.2s ease;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.celoe-tab-btn:hover {
    color: #dc2626;
    background: rgba(220, 38, 38, 0.06);
}
.celoe-tab-btn.is-active {
    color: #dc2626;
    font-weight: 700;
    background: rgba(220, 38, 38, 0.1);
    border-color: rgba(220, 38, 38, 0.28);
    border-bottom-color: rgba(220, 38, 38, 0.28);
}
.celoe-white-canvas {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 26px 28px;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
}
.celoe-canvas-top {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 18px;
}
.celoe-canvas-heading {
    font-size: 21px;
    font-weight: 800;
    color: #0f172a;
    margin: 0;
    letter-spacing: -0.01em;
}
.celoe-collapse-link {
    background: transparent;
    border: none;
    color: #b91c1c;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 8px;
    border-radius: 6px;
}
.celoe-collapse-link:hover {
    background: #fef2f2;
}
.celoe-intro-poster {
    position: relative;
    background: #f7f6f2;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    padding: 28px 30px;
    overflow: hidden;
    margin-bottom: 22px;
}
.celoe-video-drawer {
    margin: -4px 0 12px;
    padding: 16px;
    background: #0f172a;
    border-radius: 12px;
    border: 1px solid #334155;
    box-shadow: 0 10px 24px rgba(15, 23, 42, 0.16);
}
.celoe-video-iframe-wrap {
    position: relative;
    width: 100%;
    padding-top: 56.25%;
    border-radius: 8px;
    overflow: hidden;
    background: #000000;
}
.celoe-video-iframe-wrap iframe {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    border: none;
}
.celoe-poster-inner {
    position: relative;
    z-index: 1;
}
.celoe-topic-sec {
    border-top: 1px solid #e5e7eb;
    padding-top: 20px;
    margin-top: 20px;
}
.celoe-topic-head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
}
.celoe-sec-chevron {
    width: 30px;
    height: 30px;
    border-radius: 50%;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    color: #334155;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.15s ease;
}
.celoe-sec-chevron:hover {
    background: #fef2f2;
    color: #b91c1c;
    border-color: #fca5a5;
}
.celoe-activity-card {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    padding: 14px 16px;
    border: 1px solid #e5e7eb;
    border-radius: 10px;
    background: #ffffff;
    margin-bottom: 10px;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.celoe-activity-card:hover {
    border-color: rgba(220, 38, 38, 0.3);
    box-shadow: 0 12px 30px -4px rgba(15, 23, 42, 0.1);
}
.celoe-act-icon {
    width: 42px;
    height: 42px;
    min-width: 42px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
}
@media (max-width: 991px) {
    .celoe-lms-shell {
        flex-direction: column;
    }
    .celoe-sidebar {
        width: 100%;
        min-width: 100%;
        position: static;
        height: auto;
        border-right: none;
        border-bottom: 1px solid #e5e7eb;
    }
    .celoe-sidebar.is-collapsed {
        display: none;
        margin-left: 0;
    }
    .celoe-main-stage {
        padding: 16px;
        width: 100%;
    }
}
<?php endif; ?>
</style>

<div class="tatc-wrap <?php echo $selected_class ? 'celoe-full-mode' : ''; ?>">

<?php if ($selected_class): ?>
    <?php
    // Filter Wadah Bab for this class
    $class_chapters = [];
    foreach ($all_chapters as $ch) {
        if ((int)$ch->schedule_id === (int)$selected_class->id ||
            strcasecmp(trim($ch->batch_code), trim($selected_class->batch_code)) === 0) {
            $class_chapters[] = $ch;
        }
    }
    usort($class_chapters, function($a, $b) {
        return strnatcasecmp($a->chapter_no, $b->chapter_no);
    });

    // Next suggested Bab number
    $next_bab_num = count($class_chapters) + 1;
    $next_bab_label = 'Bab ' . $next_bab_num;

    // Collect materials, exams, and assignments for this class
    $class_modules = [];
    foreach ($all_modules as $m) {
        if (strcasecmp(trim($m->batch_code), trim($selected_class->batch_code)) === 0 ||
            strcasecmp(trim($m->batch_code), 'Semua Batch') === 0) {
            $class_modules[] = $m;
        }
    }

    $class_exams = [];
    foreach ($all_exams as $ex) {
        if (strcasecmp(trim($ex->batch_code), trim($selected_class->batch_code)) === 0 ||
            stripos($selected_class->category_type, $ex->category_type) !== false ||
            stripos($ex->category_type, $selected_class->category_type) !== false) {
            $class_exams[] = $ex;
        }
    }

    $class_assignments = [];
    foreach ($all_assignments as $asg) {
        if ((int)$asg->schedule_id === (int)$selected_class->id ||
            strcasecmp(trim($asg->batch_code), trim($selected_class->batch_code)) === 0) {
            $class_assignments[] = $asg;
        }
    }

    // Pre-build structured tree per Bab so Course Menu sidebar & Main Syllabus share identical items
    $chapters_tree = [];
    foreach ($class_chapters as $idx_c => $ch_obj) {
        $cid_k = (int)$ch_obj->id;
        $c_mats = [];
        foreach ($class_modules as $m) {
            if ((int)$m->chapter_id === $cid_k ||
                (empty($m->chapter_id) && strcasecmp(trim($m->chapter_no), trim($ch_obj->chapter_no)) === 0)) {
                $c_mats[] = $m;
            }
        }
        $c_exs = [];
        foreach ($class_exams as $ex) {
            if ((int)($ex->chapter_id ?? 0) === $cid_k ||
                (empty($ex->chapter_id) && strcasecmp(trim($ex->chapter_no ?? 'Bab 1'), trim($ch_obj->chapter_no)) === 0)) {
                $c_exs[] = $ex;
            }
        }
        $c_asgs = [];
        foreach ($class_assignments as $asg) {
            if ((int)($asg->chapter_id ?? 0) === $cid_k ||
                (empty($asg->chapter_id) && strcasecmp(trim($asg->chapter_no ?? 'Bab 1'), trim($ch_obj->chapter_no)) === 0)) {
                $c_asgs[] = $asg;
            }
        }
        $chapters_tree[] = [
            'num'         => $idx_c + 1,
            'chapter'     => $ch_obj,
            'materials'   => $c_mats,
            'exams'       => $c_exs,
            'assignments' => $c_asgs,
        ];
    }

    // Fetch enrolled/approved students for this class (for CeLOE Attendance & Participants & Grades)
    $enrolled_regs = $DB->get_records_select(
        'amto_registrations',
        '(schedule_id = :sid OR schedule_id = 0) AND status = \'approved\'',
        ['sid' => $selected_class->id],
        'fullname ASC'
    );
    $class_participants = [];
    $seen_p_unames = [];
    foreach ($enrolled_regs as $er) {
        $uk = strtolower(trim($er->username));
        if ($uk === '' || isset($seen_p_unames[$uk])) {
            continue;
        }
        $seen_p_unames[$uk] = true;
        $uid_val = (int)$er->userid;
        if ($uid_val <= 0) {
            $mu = $DB->get_record('user', ['username' => $uk, 'deleted' => 0]);
            $uid_val = $mu ? (int)$mu->id : (1000 + (int)$er->id);
        }
        $class_participants[$uid_val] = (object)[
            'userid'          => $uid_val,
            'username'        => $er->username,
            'fullname'        => $er->fullname,
            'email'           => $er->email ?? '',
            'registration_no' => $er->registration_no,
            'organization'    => $er->organization,
        ];
    }

    // Fetch all recorded attendance rows for this class (keyed per Pertemuan 1-100)
    $class_attendance = $DB->get_records('amto_attendance', ['schedule_id' => $selected_class->id], 'meeting_no ASC, session_date ASC, timemodified ASC, id ASC');
    $att_by_meet_user = [];
    $recorded_meetings = [];
    foreach ($class_attendance as $att) {
        $mno = isset($att->meeting_no) && (int)$att->meeting_no >= 1 ? (int)$att->meeting_no : 1;
        $dkey = trim((string)$att->session_date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dkey)) {
            $dkey = date('Y-m-d', (int)$att->timemodified ?: time());
        }
        $uk = strtolower(trim($att->username));
        $att_by_meet_user[$mno][$uk] = $att;

        $mode_val = isset($att->session_mode) && trim((string)$att->session_mode) !== ''
            ? trim((string)$att->session_mode)
            : 'Tatap Muka (Teori)';
        $notes_val = isset($att->session_notes) ? trim((string)$att->session_notes) : '';

        $recorded_meetings[$mno] = [
            'meeting_no'  => $mno,
            'label'       => 'Pertemuan ' . $mno,
            'date'        => $dkey,
            'mode'        => $mode_val,
            'notes'       => $notes_val,
            'recorded_by' => trim((string)$att->recorded_by) ?: $selected_class->instructor_name,
        ];
    }
    ksort($recorded_meetings, SORT_NUMERIC);

    $att_stats_by_user = [];
    foreach ($att_by_meet_user as $mno => $users_map) {
        foreach ($users_map as $uk => $att_row) {
            if (!isset($att_stats_by_user[$uk])) {
                $att_stats_by_user[$uk] = ['Hadir' => 0, 'Sakit' => 0, 'Alpa' => 0, 'Total' => 0];
            }
            $st = in_array($att_row->status, ['Hadir', 'Sakit', 'Alpa'], true) ? $att_row->status : 'Hadir';
            $att_stats_by_user[$uk][$st]++;
            $att_stats_by_user[$uk]['Total']++;
        }
    }

    // Indonesian Date Formatter & Active Pertemuan calculation
    $indo_days = ['Sun' => 'Minggu', 'Mon' => 'Senin', 'Tue' => 'Selasa', 'Wed' => 'Rabu', 'Thu' => 'Kamis', 'Fri' => 'Jumat', 'Sat' => 'Sabtu'];
    $indo_months = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
    $fmt_indo_date = function(string $ymd, bool $with_day = false) use ($indo_days, $indo_months): string {
        $ts = strtotime($ymd);
        if (!$ts) {
            return $ymd;
        }
        $d_str = date('d', $ts) . ' ' . ($indo_months[(int)date('n', $ts)] ?? date('M', $ts)) . ' ' . date('Y', $ts);
        if ($with_day) {
            $day_nm = $indo_days[date('D', $ts)] ?? date('D', $ts);
            return $day_nm . ', ' . $d_str;
        }
        return $d_str;
    };

    $next_unrecorded_meet = 1;
    for ($mi = 1; $mi <= 100; $mi++) {
        if (!isset($recorded_meetings[$mi])) {
            $next_unrecorded_meet = $mi;
            break;
        }
    }

    $req_meet = optional_param('att_meet', 0, PARAM_INT);
    if ($req_meet >= 1 && $req_meet <= 100) {
        $sel_meet_no = $req_meet;
    } else if ($can_take_attendance) {
        $sel_meet_no = $next_unrecorded_meet;
    } else if (!empty($recorded_meetings)) {
        $sel_meet_no = (int)array_key_last($recorded_meetings);
    } else {
        $sel_meet_no = 1;
    }

    $sel_meet_label = 'Pertemuan ' . $sel_meet_no;
    $is_existing_meet = isset($recorded_meetings[$sel_meet_no]);
    $active_meet_date = $is_existing_meet ? $recorded_meetings[$sel_meet_no]['date'] : date('Y-m-d');
    $active_meet_mode = $is_existing_meet ? $recorded_meetings[$sel_meet_no]['mode'] : 'Tatap Muka (Teori)';
    $active_meet_notes = $is_existing_meet ? $recorded_meetings[$sel_meet_no]['notes'] : '';

    // Active CeLOE Course Tab ('course', 'presensi', 'participants', 'grades', 'competencies')
    $req_ctab = strtolower(trim(optional_param('ctab', '', PARAM_ALPHA)));
    $allowed_ctabs = ['course', 'presensi', 'participants', 'grades', 'competencies'];
    if (in_array($req_ctab, $allowed_ctabs, true)) {
        $initial_ctab = $req_ctab;
    } else if ($req_meet > 0) {
        $initial_ctab = 'presensi';
    } else {
        $initial_ctab = 'course';
    }

    $course_full_code = strtoupper($selected_class->batch_code . ' - ' . $selected_class->program_name);
    ?>

    <!-- FLOATING RE-OPEN COURSE MENU BUTTON (WHEN SIDEBAR IS COLLAPSED) -->
    <button type="button" id="celoeOpenSidebarBtn" class="celoe-sidebar-open-btn" onclick="celoeToggleSidebar(true)">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        <span>Course Menu</span>
    </button>

    <!-- LEVEL 2: TAMPILAN KELAS ALA CeLOE LMS TELKOM UNIVERSITY (SIDEBAR COURSE MENU + BANNER + TABS + COLLAPSIBLE TOPICS) -->
    <div class="celoe-lms-shell">

        <!-- KIRI: SIDEBAR COURSE MENU ALA CeLOE LMS TELKOM UNIVERSITY -->
        <aside id="celoeCourseSidebar" class="celoe-sidebar">
            <div class="celoe-sidebar-top">
                <button type="button" class="celoe-icon-btn" title="Tutup Course Menu" onclick="celoeToggleSidebar(false)">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
                <a href="/amto/repository.php" class="celoe-icon-btn" title="Kembali ke Daftar Semua Kelas">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="5" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="12" cy="19" r="1.4"/></svg>
                </a>
            </div>

            <div class="celoe-sidebar-heading">Course Menu</div>

            <!-- MENU BOX 0: INFORMASI UTAMA KELAS & PRESENSI -->
            <div class="celoe-menu-box">
                <button type="button" class="celoe-menu-box-head is-primary-box" onclick="celoeToggleMenuBox('cmenuBox_0')">
                    <span class="celoe-menu-box-title" title="<?php echo s($course_full_code); ?>"><?php echo s($course_full_code); ?></span>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="18 15 12 9 6 15"/></svg>
                </button>
                <div id="cmenuBox_0" class="celoe-menu-box-body">
                    <a href="javascript:void(0)" class="celoe-nav-link" onclick="celoeSwitchTab('course'); celoeScrollTo('celoeIntroSec');">
                        <span class="celoe-nav-txt">Announcements &amp; Info Kelas</span>
                    </a>
                    <a href="javascript:void(0)" class="celoe-nav-link" onclick="celoeSwitchTab('presensi');">
                        <span class="celoe-nav-circle"></span>
                        <span class="celoe-nav-txt">Jadwal &amp; Presensi (<?php echo count($recorded_meetings); ?> Sesi)</span>
                    </a>
                </div>
            </div>

            <!-- MENU BOX 1: KONTRAK PELATIHAN -->
            <div class="celoe-menu-box">
                <button type="button" class="celoe-menu-box-head" onclick="celoeToggleMenuBox('cmenuBox_kontrak')">
                    <span class="celoe-menu-box-title">KONTRAK PELATIHAN</span>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="18 15 12 9 6 15"/></svg>
                </button>
                <div id="cmenuBox_kontrak" class="celoe-menu-box-body">
                    <a href="javascript:void(0)" class="celoe-nav-link" onclick="celoeSwitchTab('course'); celoeScrollTo('celoeIntroSec');">
                        <span class="celoe-nav-circle"></span>
                        <span class="celoe-nav-txt">KONTRAK PELATIHAN CASR 147</span>
                    </a>
                </div>
            </div>

            <!-- MENU BOX PER BAB (1 - ..., 2 - ..., DST.) -->
            <?php foreach ($chapters_tree as $ct_node): ?>
                <?php
                $sb_ch = $ct_node['chapter'];
                $sb_cid = (int)$sb_ch->id;
                $sb_head_lbl = $ct_node['num'] . ' - ' . $sb_ch->title;
                ?>
                <div class="celoe-menu-box">
                    <button type="button" class="celoe-menu-box-head" onclick="celoeToggleMenuBox('cmenuBox_ch_<?php echo $sb_cid; ?>')">
                        <span class="celoe-menu-box-title" title="<?php echo s($sb_head_lbl); ?>"><?php echo s($sb_head_lbl); ?></span>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="18 15 12 9 6 15"/></svg>
                    </button>
                    <div id="cmenuBox_ch_<?php echo $sb_cid; ?>" class="celoe-menu-box-body">
                        <?php if (empty($ct_node['materials']) && empty($ct_node['exams']) && empty($ct_node['assignments'])): ?>
                            <a href="javascript:void(0)" class="celoe-nav-link" onclick="celoeGoToSection('celoeBabSec_<?php echo $sb_cid; ?>', <?php echo $sb_cid; ?>)">
                                <span class="celoe-nav-circle"></span>
                                <span class="celoe-nav-txt" style="color:#94a3b8;"><?php echo s($sb_ch->chapter_no); ?> (Belum ada item)</span>
                            </a>
                        <?php else: ?>
                            <?php foreach ($ct_node['materials'] as $sb_m): ?>
                                <a href="javascript:void(0)" class="celoe-nav-link" title="<?php echo s($sb_m->title); ?>" onclick="celoeGoToSection('celoeBabSec_<?php echo $sb_cid; ?>', <?php echo $sb_cid; ?>)">
                                    <span class="celoe-nav-circle"></span>
                                    <span class="celoe-nav-txt"><?php echo s($sb_m->title); ?></span>
                                </a>
                            <?php endforeach; ?>
                            <?php foreach ($ct_node['exams'] as $sb_ex): ?>
                                <a href="javascript:void(0)" class="celoe-nav-link" title="<?php echo s($sb_ex->title); ?>" onclick="celoeGoToSection('celoeBabSec_<?php echo $sb_cid; ?>', <?php echo $sb_cid; ?>)">
                                    <span class="celoe-nav-circle"></span>
                                    <span class="celoe-nav-txt"><?php echo s($sb_ex->exam_code . ' - ' . $sb_ex->title); ?></span>
                                </a>
                            <?php endforeach; ?>
                            <?php foreach ($ct_node['assignments'] as $sb_asg): ?>
                                <a href="javascript:void(0)" class="celoe-nav-link" title="<?php echo s($sb_asg->title); ?>" onclick="celoeGoToSection('celoeBabSec_<?php echo $sb_cid; ?>', <?php echo $sb_cid; ?>)">
                                    <span class="celoe-nav-circle"></span>
                                    <span class="celoe-nav-txt"><?php echo s($sb_asg->title); ?></span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </aside>

        <!-- KANAN: AREA KONTEN UTAMA KELAS ALA CeLOE LMS TELKOM UNIVERSITY -->
        <main class="celoe-main-stage">

            <!-- BANNER PIXEL-MOSAIC MAROON GELAP ALA CeLOE -->
            <div class="celoe-hero-banner">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <a href="/amto/repository.php" class="tatc-btn-outline" style="background: rgba(255,255,255,0.12); color:#ffffff !important; border-color: rgba(255,255,255,0.28); padding: 6px 13px; font-size: 12px; backdrop-filter: blur(4px);">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
                        <span>Daftar Kelas Saya</span>
                    </a>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="tatc-btn-outline" style="background: rgba(255,255,255,0.14); color:#ffffff !important; border-color: rgba(255,255,255,0.32); padding: 6px 13px; font-size: 12px; font-weight:700;" onclick="celoeSwitchTab('presensi');">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <span>Jadwal &amp; Presensi Kelas</span>
                        </button>
                        <?php if ($can_manage): ?>
                            <button type="button" class="tatc-btn-outline" style="background:#ffffff; color:#b91c1c !important; border:none; padding: 6px 14px; font-size: 12px; font-weight:800;" onclick="celoeSwitchTab('course'); var f=document.getElementById('tatcCreateBabPanel'); f.style.display=(f.style.display==='none'?'block':'none'); if(f.style.display==='block') f.scrollIntoView({behavior:'smooth', block:'center'});">
                                <span>+ Tambah Bab Baru</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="margin-top: 36px;">
                    <div class="celoe-crumb-row">
                        <span class="celoe-crumb-pill pill-mint">TATC AMTO (147D-19)</span>
                        <span class="celoe-crumb-sep">/</span>
                        <span class="celoe-crumb-pill pill-sage">PROGRAM <?php echo s(strtoupper($selected_class->category_type)); ?></span>
                        <span class="celoe-crumb-sep">/</span>
                        <span class="celoe-crumb-pill pill-white"><?php echo s(strtoupper($selected_class->batch_code)); ?></span>
                    </div>
                    <h1 class="celoe-banner-title">
                        <?php echo s(strtoupper($selected_class->program_name . ' ' . $selected_class->batch_code)); ?>
                    </h1>
                </div>
            </div>

            <!-- HORIZONTAL SECONDARY TABS ALA CeLOE (Course | Presensi | Participants | Grades | Competencies) -->
            <div class="celoe-tabs-bar" role="tablist">
                <button type="button" id="celoeTabBtn_course" class="celoe-tab-btn <?php echo ($initial_ctab === 'course') ? 'is-active' : ''; ?>" onclick="celoeSwitchTab('course')">
                    Course
                </button>
                <button type="button" id="celoeTabBtn_presensi" class="celoe-tab-btn <?php echo ($initial_ctab === 'presensi') ? 'is-active' : ''; ?>" onclick="celoeSwitchTab('presensi')">
                    Presensi (<?php echo count($recorded_meetings); ?>)
                </button>
                <button type="button" id="celoeTabBtn_participants" class="celoe-tab-btn <?php echo ($initial_ctab === 'participants') ? 'is-active' : ''; ?>" onclick="celoeSwitchTab('participants')">
                    Participants (<?php echo count($class_participants) + 1; ?>)
                </button>
                <button type="button" id="celoeTabBtn_grades" class="celoe-tab-btn <?php echo ($initial_ctab === 'grades') ? 'is-active' : ''; ?>" onclick="celoeSwitchTab('grades')">
                    Grades
                </button>
                <button type="button" id="celoeTabBtn_competencies" class="celoe-tab-btn <?php echo ($initial_ctab === 'competencies') ? 'is-active' : ''; ?>" onclick="celoeSwitchTab('competencies')">
                    Competencies
                </button>
            </div>

            <?php if ($notice_msg !== ''): ?>
                <div class="alert alert-<?php echo $notice_type; ?> mb-3" style="border-radius:10px; font-size:13.5px;">
                    <?php echo $notice_msg; ?>
                </div>
            <?php endif; ?>

            <!-- ========================================================================= -->
            <!-- TAB 1: COURSE (SILABUS, DESKRIPSI PELATIHAN, BAB 1..N, MATERI, QUIZ, TUGAS) -->
            <!-- ========================================================================= -->
            <div id="celoeTabPane_course" style="display: <?php echo ($initial_ctab === 'course') ? 'block' : 'none'; ?>;">

                <?php if ($can_manage): ?>
                <!-- FORM BUAT WADAH BAB BARU -->
                <div id="tatcCreateBabPanel" class="tatc-panel" style="display: <?php echo empty($class_chapters) ? 'block' : 'none'; ?>; border: 2px solid #fecaca; margin-bottom: 18px;">
                    <div class="tatc-panel-header">
                        <div>
                            <h2 class="tatc-panel-title">Buat Bab / Topik Pembelajaran Baru</h2>
                            <p class="tatc-panel-sub">Tambahkan wadah Bab terlebih dahulu (misalnya <strong>Bab 1</strong>, <strong>Bab 2</strong>). Setelah Bab dibuat, tambahkan <strong>Materi</strong>, <strong>Quiz/Ujian</strong>, atau <strong>Assignment</strong> di dalamnya.</p>
                        </div>
                        <span class="tatc-badge tatc-badge-open">Kelas: <?php echo s($selected_class->program_name); ?></span>
                    </div>

                    <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>">
                        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                        <input type="hidden" name="action" value="create_chapter">
                        <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                        <input type="hidden" name="batch_code" value="<?php echo s($selected_class->batch_code); ?>">

                        <div class="tatc-form-grid mb-3">
                            <div>
                                <label class="tatc-label">Urutan Bab *</label>
                                <select name="chapter_no" class="tatc-select">
                                    <?php for ($bi = 1; $bi <= 16; $bi++): ?>
                                        <?php $bl = 'Bab ' . $bi; ?>
                                        <option value="<?php echo $bl; ?>" <?php echo ($bl === $next_bab_label) ? 'selected' : ''; ?>><?php echo $bl; ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                            <div>
                                <label class="tatc-label">Judul Topik Bab *</label>
                                <input type="text" name="title" class="tatc-input" placeholder="Contoh: Pengenalan Pesawat & Regulasi CASR 147" required>
                            </div>
                            <div>
                                <label class="tatc-label">Deskripsi Singkat Bab (Opsional)</label>
                                <input type="text" name="description" class="tatc-input" placeholder="Contoh: Pokok bahasan dasar dan pengantar materi">
                            </div>
                        </div>

                        <div class="d-flex justify-content-end gap-2">
                            <button type="button" class="tatc-btn-outline" onclick="document.getElementById('tatcCreateBabPanel').style.display='none';">Batal</button>
                            <button type="submit" class="tatc-btn-red">+ Simpan &amp; Buat Bab</button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>

                <div class="celoe-white-canvas">
                    <!-- HEADER KANVAS PUTIH: KODE - NAMA KELAS & COLLAPSE ALL -->
                    <div class="celoe-canvas-top">
                        <h2 class="celoe-canvas-heading"><?php echo s($course_full_code); ?></h2>
                        <div class="d-flex align-items-center gap-2">
                            <?php if ($can_manage): ?>
                                <button type="button" class="tatc-btn-red" style="padding: 6px 13px; font-size: 12px;" onclick="var f=document.getElementById('tatcCreateBabPanel'); f.style.display=(f.style.display==='none'?'block':'none');">
                                    + Tambah Bab
                                </button>
                            <?php endif; ?>
                            <button type="button" id="celoeCollapseAllBtn" class="celoe-collapse-link" data-collapsed="0" onclick="celoeToggleAllSections(this)">
                                <span id="celoeCollapseAllTxt">Collapse all</span>
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><polyline points="6 9 12 15 18 9"/></svg>
                            </button>
                        </div>
                    </div>

                    <!-- SECTION UMUM: DESKRIPSI MATA PELATIHAN & KONTRAK KELAS (ALA BANNER GRAFIS CeLOE) -->
                    <div id="celoeIntroSec">
                        <div style="font-size: 13.5px; font-weight: 700; color: #1e3a8a; margin-bottom: 12px;">
                            Deskripsi Program Pelatihan &amp; Kontrak Kelas
                        </div>

                        <div class="celoe-intro-poster">
                            <div class="celoe-poster-inner">
                                <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px; color:#c8102e; font-weight:900; font-size:14px; letter-spacing:2px;">
                                    <span>&gt;&gt;&gt;&gt;</span>
                                    <span style="font-size:11.5px; color:#475569; letter-spacing:0.06em;">TELKOM UNIVERSITY AVIATION TRAINING CENTER &bull; AMTO 147D-19</span>
                                </div>

                                <div style="font-size: 26px; font-weight: 900; color: #c8102e; letter-spacing: -0.01em; line-height: 1.15; margin-bottom: 6px;">
                                    <?php echo s(strtoupper($selected_class->program_name)); ?>
                                </div>
                                <div style="font-size: 14px; font-weight: 700; color: #1e293b; margin-bottom: 18px;">
                                    Metode Pelaksanaan: <?php echo s($selected_class->training_mode); ?> &bull; Kategori: <?php echo s($selected_class->category_type); ?>
                                </div>

                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:12px; background: rgba(255,255,255,0.88); border:1px solid #e2e8f0; border-radius:10px; padding:14px 16px;">
                                    <div>
                                        <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Instruktur Pengampu</div>
                                        <div style="font-size:13.5px; font-weight:800; color:#0f172a; margin-top:2px;"><?php echo s($selected_class->instructor_name); ?></div>
                                    </div>
                                    <div>
                                        <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Ruangan / Hangar</div>
                                        <div style="font-size:13.5px; font-weight:800; color:#0f172a; margin-top:2px;"><?php echo s($selected_class->room_location); ?></div>
                                    </div>
                                    <div>
                                        <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Periode &amp; Jadwal Sesi</div>
                                        <div style="font-size:13px; font-weight:700; color:#0f172a; margin-top:2px;"><?php echo s($selected_class->start_date); ?> s/d <?php echo s($selected_class->end_date); ?></div>
                                        <div style="font-size:11.5px; color:#64748b;"><?php echo s($selected_class->schedule_time); ?></div>
                                    </div>
                                    <div>
                                        <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Kontrak Kelulusan CASR 147</div>
                                        <div style="font-size:12.5px; font-weight:800; color:#15803d; margin-top:2px;">Presensi &ge; 80% &amp; Nilai &ge; 75</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- DAFTAR TOPIK / BAB SILABUS COLLAPSIBLE ALA CeLOE (1 - ..., 2 - ..., DST.) -->
                    <?php if (empty($chapters_tree)): ?>
                        <div class="text-center py-5" style="border-top: 1px solid #e5e7eb;">
                            <div style="font-weight: 800; color: #0f172a; font-size: 16px; margin-bottom: 6px;">
                                Belum Ada Topik / Bab Silabus pada Kelas Ini
                            </div>
                            <p class="text-muted mb-0" style="font-size: 13.5px; max-width: 540px; margin: 0 auto;">
                                <?php if ($can_manage): ?>
                                    Klik tombol <strong>"+ Tambah Bab"</strong> di atas untuk membuat topik pembelajaran pertama (misal: Bab 1).
                                <?php else: ?>
                                    Instruktur belum mengunggah topik silabus pada kelas ini.
                                <?php endif; ?>
                            </p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($chapters_tree as $ct_node): ?>
                            <?php
                            $sec_num = (int)$ct_node['num'];
                            $ch = $ct_node['chapter'];
                            $cid = (int)$ch->id;
                            $ch_materials = $ct_node['materials'];
                            $ch_exams = $ct_node['exams'];
                            $ch_assignments = $ct_node['assignments'];
                            ?>
                            <section id="celoeBabSec_<?php echo $cid; ?>" class="celoe-topic-sec">
                                <div class="celoe-topic-head">
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <button type="button" class="celoe-sec-chevron" onclick="celoeToggleTopicBody(<?php echo $cid; ?>)" title="Buka / Tutup Topik">
                                            <svg id="celoeSecIcon_<?php echo $cid; ?>" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"/></svg>
                                        </button>
                                        <h3 style="font-size: 18px; font-weight: 800; color: #0f172a; margin: 0;">
                                            <?php echo $sec_num . ' - ' . s($ch->title); ?>
                                        </h3>
                                        <span class="tatc-doc-pill" style="margin:0; background:#fef2f2; color:#b91c1c; border-color:#fecaca; font-weight:700;">
                                            <?php echo s($ch->chapter_no); ?>
                                        </span>
                                    </div>

                                    <?php if ($can_manage): ?>
                                        <div class="d-flex flex-wrap gap-1 align-items-center">
                                            <button type="button" class="tatc-btn-red" style="padding: 5px 11px; font-size: 11.5px;" onclick="celoeEnsureTopicOpen(<?php echo $cid; ?>); var d=document.getElementById('addMatDrawer_<?php echo $cid; ?>'); d.style.display=(d.style.display==='none'?'block':'none'); document.getElementById('addExDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('addAsgDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('editChDrawer_<?php echo $cid; ?>').style.display='none';">
                                                + Materi
                                            </button>
                                            <button type="button" class="tatc-btn-outline" style="padding: 5px 11px; font-size: 11.5px; border-color:#f59e0b; color:#b45309 !important; background:#fffbeb; font-weight:700;" onclick="celoeEnsureTopicOpen(<?php echo $cid; ?>); var d=document.getElementById('addExDrawer_<?php echo $cid; ?>'); d.style.display=(d.style.display==='none'?'block':'none'); document.getElementById('addMatDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('addAsgDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('editChDrawer_<?php echo $cid; ?>').style.display='none';">
                                                + Quiz / Ujian
                                            </button>
                                            <button type="button" class="tatc-btn-outline" style="padding: 5px 11px; font-size: 11.5px; border-color:#8b5cf6; color:#6d28d9 !important; background:#f5f3ff; font-weight:700;" onclick="celoeEnsureTopicOpen(<?php echo $cid; ?>); var d=document.getElementById('addAsgDrawer_<?php echo $cid; ?>'); d.style.display=(d.style.display==='none'?'block':'none'); document.getElementById('addMatDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('addExDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('editChDrawer_<?php echo $cid; ?>').style.display='none';">
                                                + Assignment
                                            </button>
                                            <button type="button" class="tatc-btn-outline" style="padding: 5px 10px; font-size: 11.5px; color:#1d4ed8 !important; border-color:#bfdbfe; background:#eff6ff;" onclick="celoeEnsureTopicOpen(<?php echo $cid; ?>); var d=document.getElementById('editChDrawer_<?php echo $cid; ?>'); d.style.display=(d.style.display==='none'?'block':'none'); document.getElementById('addMatDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('addExDrawer_<?php echo $cid; ?>').style.display='none'; document.getElementById('addAsgDrawer_<?php echo $cid; ?>').style.display='none';">
                                                Edit
                                            </button>
                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" style="display:inline;" onsubmit="return confirm('Nonaktifkan <?php echo s($ch->chapter_no); ?> beserta seluruh isinya?');">
                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                <input type="hidden" name="action" value="delete_chapter">
                                                <input type="hidden" name="chapter_id" value="<?php echo $cid; ?>">
                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                <button type="submit" class="tatc-btn-outline" style="padding: 5px 10px; font-size: 11.5px; color:#b91c1c !important; border-color:#fecaca; background:#fef2f2;">
                                                    Hapus
                                                </button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div id="celoeSecBody_<?php echo $cid; ?>" class="celoe-sec-body-item" style="padding-left: 4px;">
                                    <?php if (!empty($ch->description)): ?>
                                        <div style="font-size: 13.5px; color: #475569; margin-bottom: 14px; padding-left: 34px;">
                                            <?php echo s($ch->description); ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($can_manage): ?>
                                        <!-- DRAWER 1: FORM TAMBAH MATERI KE BAB INI -->
                                        <div id="addMatDrawer_<?php echo $cid; ?>" class="celoe-inline-drawer" style="display:none;">
                                            <div style="font-weight:800; color:#0f172a; font-size:14px; margin-bottom:10px;">
                                                Tambah Materi Pembelajaran ke Dalam <?php echo s($ch->chapter_no); ?> (<?php echo s($ch->title); ?>)
                                            </div>
                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" enctype="multipart/form-data">
                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                <input type="hidden" name="action" value="add_material_to_chapter">
                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                <input type="hidden" name="chapter_id" value="<?php echo $cid; ?>">
                                                <input type="hidden" name="chapter_no" value="<?php echo s($ch->chapter_no); ?>">
                                                <input type="hidden" name="batch_code" value="<?php echo s($selected_class->batch_code); ?>">
                                                <input type="hidden" name="category_type" value="<?php echo s($selected_class->category_type); ?>">

                                                <div class="tatc-form-grid mb-3">
                                                    <div>
                                                        <label class="tatc-label">Judul Materi *</label>
                                                        <input type="text" name="title" class="tatc-input" placeholder="Contoh: Video Pengenalan Sistem Pesawat / Slide Bab 1" required>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Jenis Bahan Ajar</label>
                                                        <select name="file_type" class="tatc-select">
                                                            <option value="PDF Training Manual">PDF Training Manual (MTPM)</option>
                                                            <option value="Slide Presentasi Kelas">Slide Presentasi Kelas (PPT/PDF)</option>
                                                            <option value="Panduan Praktik Hangar (Job Card)">Panduan Praktik Hangar (Job Card)</option>
                                                            <option value="Video Pembelajaran">Video Pembelajaran (MP4 / WebM / YouTube / Drive)</option>
                                                        </select>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Upload File Materi / Video (PDF, PPT, DOC, Gambar, MP4/WebM/MOV — Maks 2 GB)</label>
                                                        <input type="file" name="repo_file" class="tatc-input" accept=".pdf,.ppt,.pptx,.doc,.docx,.mp4,.webm,.mov,.m4v,.ogg,.ogv,.zip,.png,.jpg,.jpeg">
                                                    </div>
                                                </div>
                                                <div class="tatc-form-grid mb-3">
                                                    <div>
                                                        <label class="tatc-label">Link Video Pembelajaran (Opsional — YouTube / Google Drive / Vimeo)</label>
                                                        <input type="url" name="video_url" class="tatc-input" placeholder="Contoh: https://www.youtube.com/watch?v=... atau link Google Drive">
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Keterangan / Catatan Materi (Opsional)</label>
                                                        <input type="text" name="description" class="tatc-input" placeholder="Contoh: Silakan tonton video atau pelajari dokumen ini sebelum sesi kelas dimulai.">
                                                    </div>
                                                </div>
                                                <div class="d-flex justify-content-end gap-2">
                                                    <button type="button" class="tatc-btn-outline" style="padding:6px 12px; font-size:12px;" onclick="document.getElementById('addMatDrawer_<?php echo $cid; ?>').style.display='none';">Batal</button>
                                                    <button type="submit" class="tatc-btn-red" style="padding:6px 14px; font-size:12.5px;">Simpan Materi ke <?php echo s($ch->chapter_no); ?></button>
                                                </div>
                                            </form>
                                        </div>

                                        <!-- DRAWER 2: FORM BUAT UJIAN / ASSESSMENT DI BAB INI -->
                                        <div id="addExDrawer_<?php echo $cid; ?>" class="celoe-inline-drawer" style="display:none; background:#fffdf5; border-color:#fde68a;">
                                            <div style="font-weight:800; color:#78350f; font-size:14px; margin-bottom:10px;">
                                                Buat Ujian / Assessment Baru di Dalam <?php echo s($ch->chapter_no); ?> (<?php echo s($ch->title); ?>)
                                            </div>
                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>">
                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                <input type="hidden" name="action" value="add_exam_to_chapter">
                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                <input type="hidden" name="chapter_id" value="<?php echo $cid; ?>">
                                                <input type="hidden" name="chapter_no" value="<?php echo s($ch->chapter_no); ?>">
                                                <input type="hidden" name="batch_code" value="<?php echo s($selected_class->batch_code); ?>">
                                                <input type="hidden" name="category_type" value="<?php echo s($selected_class->category_type); ?>">

                                                <div class="tatc-form-grid mb-3">
                                                    <div>
                                                        <label class="tatc-label">Judul Ujian / Quiz *</label>
                                                        <input type="text" name="title" class="tatc-input" placeholder="Contoh: Quiz Evaluasi <?php echo s($ch->chapter_no); ?>" required>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Kode Ujian (Opsional)</label>
                                                        <input type="text" name="exam_code" class="tatc-input" placeholder="Otomatis jika dikosongkan">
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Format Quiz / Ujian *</label>
                                                        <select name="exam_type" class="tatc-select">
                                                            <option value="Quiz Pilihan Ganda (Multiple Choice)">Pilihan Ganda (Multiple Choice)</option>
                                                            <option value="Quiz Essay (Uraian)">Essay (Uraian)</option>
                                                            <option value="Quiz Campuran (Pilihan Ganda & Essay)">Campuran (Pilihan Ganda &amp; Essay)</option>
                                                            <option value="Practical Assessment (Hangar)">Practical Assessment (Hangar)</option>
                                                        </select>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Deadline Quiz (Tanggal &amp; Jam) *</label>
                                                        <input type="datetime-local" name="exam_date" class="tatc-input" value="<?php echo date('Y-m-d\T23:59', strtotime('+7 days')); ?>" required>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Durasi (Menit)</label>
                                                        <input type="number" name="duration_mins" class="tatc-input" value="60" min="15">
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Passing Grade (Standar CASR 147: 75)</label>
                                                        <input type="number" name="passing_grade" class="tatc-input" value="75" min="50" max="100">
                                                    </div>
                                                    <?php echo amto_render_allow_late_field(); ?>
                                                </div>
                                                <div style="font-size:12px; color:#92400e; margin-bottom:10px;">
                                                    * Setelah Quiz dibuat, klik tombol <strong>"+ Kelola Soal &amp; Gambar"</strong> pada item Quiz tersebut untuk menambahkan butir soal <strong>Pilihan Ganda</strong> atau <strong>Essay</strong> beserta <strong>Lampiran Gambar Soal</strong>.
                                                </div>
                                                <div class="d-flex justify-content-end gap-2">
                                                    <button type="button" class="tatc-btn-outline" style="padding:6px 12px; font-size:12px;" onclick="document.getElementById('addExDrawer_<?php echo $cid; ?>').style.display='none';">Batal</button>
                                                    <button type="submit" class="tatc-btn-red" style="padding:6px 14px; font-size:12.5px;">Simpan Quiz / Ujian ke <?php echo s($ch->chapter_no); ?></button>
                                                </div>
                                            </form>
                                        </div>

                                        <!-- DRAWER 2B: FORM BUAT ASSIGNMENT (PENUGASAN) LENGKAP DENGAN DEADLINE DI BAB INI -->
                                        <div id="addAsgDrawer_<?php echo $cid; ?>" class="celoe-inline-drawer" style="display:none; background:#f5f3ff; border-color:#ddd6fe;">
                                            <div style="font-weight:800; color:#5b21b6; font-size:14px; margin-bottom:10px;">
                                                Buat Assignment (Penugasan) Baru Lengkap dengan Deadline di <?php echo s($ch->chapter_no); ?> (<?php echo s($ch->title); ?>)
                                            </div>
                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" enctype="multipart/form-data">
                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                <input type="hidden" name="action" value="add_assignment_to_chapter">
                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                <input type="hidden" name="chapter_id" value="<?php echo $cid; ?>">
                                                <input type="hidden" name="chapter_no" value="<?php echo s($ch->chapter_no); ?>">
                                                <input type="hidden" name="batch_code" value="<?php echo s($selected_class->batch_code); ?>">

                                                <div class="tatc-form-grid mb-3">
                                                    <div>
                                                        <label class="tatc-label">Judul Assignment / Penugasan *</label>
                                                        <input type="text" name="title" class="tatc-input" placeholder="Contoh: Tugas 1 - Analisis Komponen & Troubleshooting" required>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Deadline Pengumpulan (Tanggal &amp; Jam Batas Akhir) *</label>
                                                        <input type="datetime-local" name="deadline_at" class="tatc-input" value="<?php echo date('Y-m-d\T23:59', strtotime('+7 days')); ?>" required>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Lampiran File / Gambar Soal Tugas (Opsional)</label>
                                                        <input type="file" name="repo_file" class="tatc-input" accept=".pdf,.ppt,.pptx,.doc,.docx,.zip,.png,.jpg,.jpeg">
                                                    </div>
                                                </div>
                                                <div class="tatc-form-grid mb-3">
                                                    <div style="grid-column: span 2;">
                                                        <label class="tatc-label">Instruksi / Deskripsi Penugasan *</label>
                                                        <input type="text" name="description" class="tatc-input" placeholder="Contoh: Kerjakan analisis sesuai gambar terlampir dan kumpulkan laporan PDF sebelum batas waktu deadline." required>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Passing Grade Assignment</label>
                                                        <input type="number" name="passing_grade" class="tatc-input" value="75" min="50" max="100">
                                                    </div>
                                                    <?php echo amto_render_allow_late_field(); ?>
                                                </div>
                                                <div class="d-flex justify-content-end gap-2">
                                                    <button type="button" class="tatc-btn-outline" style="padding:6px 12px; font-size:12px;" onclick="document.getElementById('addAsgDrawer_<?php echo $cid; ?>').style.display='none';">Batal</button>
                                                    <button type="submit" class="tatc-btn-red" style="padding:6px 14px; font-size:12.5px; background:#6d28d9;">Simpan Assignment ke <?php echo s($ch->chapter_no); ?></button>
                                                </div>
                                            </form>
                                        </div>

                                        <!-- DRAWER 4: FORM EDIT BAB -->
                                        <div id="editChDrawer_<?php echo $cid; ?>" class="celoe-inline-drawer" style="display:none; background:#eff6ff; border-color:#bfdbfe;">
                                            <div style="font-weight:800; color:#1e3a8a; font-size:14px; margin-bottom:10px;">
                                                Edit Informasi <?php echo s($ch->chapter_no); ?>
                                            </div>
                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>">
                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                <input type="hidden" name="action" value="edit_chapter">
                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                <input type="hidden" name="chapter_id" value="<?php echo $cid; ?>">

                                                <div class="tatc-form-grid mb-3">
                                                    <div>
                                                        <label class="tatc-label">Urutan Bab *</label>
                                                        <select name="chapter_no" class="tatc-select">
                                                            <?php for ($bi = 1; $bi <= 16; $bi++): ?>
                                                                <?php $bl = 'Bab ' . $bi; ?>
                                                                <option value="<?php echo $bl; ?>" <?php echo (strcasecmp($ch->chapter_no, $bl) === 0) ? 'selected' : ''; ?>><?php echo $bl; ?></option>
                                                            <?php endfor; ?>
                                                        </select>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Judul Topik Bab *</label>
                                                        <input type="text" name="title" class="tatc-input" value="<?php echo s($ch->title); ?>" required>
                                                    </div>
                                                    <div>
                                                        <label class="tatc-label">Deskripsi Singkat Bab</label>
                                                        <input type="text" name="description" class="tatc-input" value="<?php echo s((string)$ch->description); ?>">
                                                    </div>
                                                </div>
                                                <div class="d-flex justify-content-end gap-2">
                                                    <button type="button" class="tatc-btn-outline" style="padding:6px 12px; font-size:12px;" onclick="document.getElementById('editChDrawer_<?php echo $cid; ?>').style.display='none';">Batal</button>
                                                    <button type="submit" class="tatc-btn-red" style="padding:6px 14px; font-size:12.5px;">Simpan Perubahan Bab</button>
                                                </div>
                                            </form>
                                        </div>
                                    <?php endif; ?>

                                    <!-- DAFTAR AKTIVITAS DI DALAM TOPIK / BAB INI ALA CeLOE -->
                                    <?php if (empty($ch_materials) && empty($ch_exams) && empty($ch_assignments)): ?>
                                        <div style="padding: 14px 16px; border: 1px dashed #cbd5e1; border-radius: 10px; color: #64748b; font-size: 13px; margin-left: 30px;">
                                            Belum ada aktivitas pembelajaran di dalam <strong><?php echo s($ch->chapter_no); ?></strong>.
                                            <?php if ($can_manage): ?>
                                                Gunakan tombol <strong>"+ Materi"</strong>, <strong>"+ Quiz / Ujian"</strong>, atau <strong>"+ Assignment"</strong> di kanan atas topik ini.
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div style="padding-left: 30px;">
                                            <!-- ITEM MATERI (DOKUMEN & VIDEO PEMBELAJARAN) -->
                                            <?php foreach ($ch_materials as $item): ?>
                                                <?php
                                                $item_id = (int)$item->id;
                                                $item_vurl = isset($item->video_url) ? trim((string)$item->video_url) : '';
                                                $is_uploaded_video = (!empty($item->file_path) && amto_is_video_file((string)$item->file_path));
                                                $embed_info = $item_vurl !== '' ? amto_parse_video_embed($item_vurl) : ['type' => 'none', 'src' => ''];
                                                $has_inline_video = $is_uploaded_video || in_array($embed_info['type'], ['iframe', 'html5'], true);
                                                $is_video_item = $has_inline_video || ($item_vurl !== '') || (stripos((string)$item->file_type, 'Video') !== false);
                                                ?>
                                                <div class="celoe-activity-card">
                                                    <div class="d-flex align-items-start gap-3" style="max-width: 680px;">
                                                        <?php if ($is_video_item): ?>
                                                            <div class="celoe-act-icon" style="background:#fee2e2; color:#dc2626;">
                                                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/></svg>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="celoe-act-icon" style="background:#e0f2fe; color:#0284c7;">
                                                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                                                            </div>
                                                        <?php endif; ?>
                                                        <div>
                                                            <div style="font-size:10.5px; font-weight:800; color:<?php echo $is_video_item ? '#dc2626' : '#0284c7'; ?>; text-transform:uppercase; letter-spacing:0.04em;">
                                                                <?php echo $is_video_item ? 'VIDEO PEMBELAJARAN' : 'MODUL MATERI'; ?> &bull; <?php echo s($item->file_type); ?>
                                                                <?php if (!empty($embed_info['provider'])): ?>
                                                                    &bull; <?php echo s($embed_info['provider']); ?>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div style="font-size:14.5px; font-weight:700; color:#0f172a; margin-top:1px;">
                                                                <?php if ($has_inline_video): ?>
                                                                    <a href="javascript:void(0)" onclick="celoeToggleVideoPlayer(<?php echo $item_id; ?>)" style="color:#0f172a; text-decoration:none;">
                                                                        <?php echo s($item->title); ?>
                                                                    </a>
                                                                <?php elseif (!empty($item->file_path)): ?>
                                                                    <a href="/amto/download.php?type=repo&amp;id=<?php echo $item_id; ?>" target="_blank" style="color:#0f172a; text-decoration:none;">
                                                                        <?php echo s($item->title); ?>
                                                                    </a>
                                                                <?php elseif ($item_vurl !== ''): ?>
                                                                    <a href="<?php echo s($item_vurl); ?>" target="_blank" rel="noopener noreferrer" style="color:#0f172a; text-decoration:none;">
                                                                        <?php echo s($item->title); ?>
                                                                    </a>
                                                                <?php else: ?>
                                                                    <?php echo s($item->title); ?>
                                                                <?php endif; ?>
                                                            </div>
                                                            <?php if (!empty($item->description)): ?>
                                                                <div style="font-size: 12.5px; color: #475569; margin-top: 2px;">
                                                                    <?php echo s($item->description); ?>
                                                                </div>
                                                            <?php endif; ?>
                                                            <div style="font-size: 11.5px; color: #94a3b8; margin-top: 3px;">
                                                                Diunggah oleh: <strong><?php echo s($item->uploader_name); ?></strong> <?php echo !empty($item->file_size) ? '&bull; ' . s($item->file_size) : ''; ?>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                                        <?php if ($has_inline_video): ?>
                                                            <button type="button" id="videoToggleBtn_<?php echo $item_id; ?>" class="tatc-btn-red" style="padding: 6px 12px; font-size: 12px;" onclick="celoeToggleVideoPlayer(<?php echo $item_id; ?>)">
                                                                Putar Video
                                                            </button>
                                                        <?php endif; ?>
                                                        <?php if (!empty($item->file_path)): ?>
                                                            <a href="/amto/download.php?type=repo&amp;id=<?php echo $item_id; ?>" target="_blank" class="<?php echo $has_inline_video ? 'tatc-btn-outline' : 'tatc-btn-red'; ?>" style="padding: 6px 12px; font-size: 12px;">
                                                                <?php echo $is_uploaded_video ? 'Unduh Video' : ($can_manage ? 'Lihat File' : 'Buka / Unduh Materi'); ?>
                                                            </a>
                                                        <?php elseif ($item_vurl !== '' && !$has_inline_video): ?>
                                                            <a href="<?php echo s($item_vurl); ?>" target="_blank" rel="noopener noreferrer" class="tatc-btn-red" style="padding: 6px 12px; font-size: 12px;">
                                                                Buka Video &rarr;
                                                            </a>
                                                        <?php endif; ?>
                                                        <?php if ($can_manage): ?>
                                                            <button type="button" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px; color:#1d4ed8 !important; border-color:#bfdbfe; background:#eff6ff;" onclick="var em=document.getElementById('editMat_<?php echo $item_id; ?>'); em.style.display=(em.style.display==='none'?'block':'none');">
                                                                Edit
                                                            </button>
                                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" style="display:inline;" onsubmit="return confirm('Hapus materi ini dari <?php echo s($ch->chapter_no); ?>?');">
                                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                                <input type="hidden" name="action" value="delete_module">
                                                                <input type="hidden" name="mod_id" value="<?php echo $item_id; ?>">
                                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                                <button type="submit" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px; color:#b91c1c !important; border-color:#fecaca; background:#fef2f2;">
                                                                    Hapus
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>

                                                <?php if ($has_inline_video): ?>
                                                    <div id="videoPlayerWrap_<?php echo $item_id; ?>" class="celoe-video-drawer" style="display:none;">
                                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                                            <div style="color:#f8fafc; font-weight:700; font-size:13.5px;">
                                                                Pemutar Video: <?php echo s($item->title); ?>
                                                            </div>
                                                            <button type="button" class="tatc-btn-outline" style="padding:4px 10px; font-size:11.5px; background:rgba(255,255,255,0.1); color:#ffffff !important; border-color:rgba(255,255,255,0.25);" onclick="celoeToggleVideoPlayer(<?php echo $item_id; ?>)">
                                                                Tutup Pemutar
                                                            </button>
                                                        </div>
                                                        <?php if ($is_uploaded_video): ?>
                                                            <video id="videoEl_<?php echo $item_id; ?>" controls playsinline preload="metadata" style="width:100%; max-height:460px; border-radius:8px; background:#000000; display:block;">
                                                                <source src="/amto/download.php?type=repo&amp;id=<?php echo $item_id; ?>">
                                                                Browser Anda tidak mendukung pemutar video HTML5.
                                                            </video>
                                                        <?php elseif ($embed_info['type'] === 'iframe'): ?>
                                                            <div class="celoe-video-iframe-wrap">
                                                                <iframe
                                                                    id="videoIframe_<?php echo $item_id; ?>"
                                                                    data-src="<?php echo s($embed_info['src']); ?>"
                                                                    src=""
                                                                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen"
                                                                    referrerpolicy="strict-origin-when-cross-origin"
                                                                    allowfullscreen
                                                                ></iframe>
                                                            </div>
                                                        <?php elseif ($embed_info['type'] === 'html5'): ?>
                                                            <video id="videoEl_<?php echo $item_id; ?>" controls playsinline preload="metadata" style="width:100%; max-height:460px; border-radius:8px; background:#000000; display:block;" src="<?php echo s($embed_info['src']); ?>">
                                                                Browser Anda tidak mendukung pemutar video HTML5.
                                                            </video>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>

                                                <?php if ($can_manage): ?>
                                                    <div id="editMat_<?php echo $item_id; ?>" class="celoe-inline-drawer" style="display:none; background:#eff6ff; border-color:#bfdbfe;">
                                                        <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" enctype="multipart/form-data">
                                                            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                            <input type="hidden" name="action" value="edit_material">
                                                            <input type="hidden" name="mod_id" value="<?php echo $item_id; ?>">
                                                            <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                            <div class="tatc-form-grid mb-2">
                                                                <div>
                                                                    <label class="tatc-label">Judul Materi *</label>
                                                                    <input type="text" name="title" class="tatc-input" value="<?php echo s($item->title); ?>" required>
                                                                </div>
                                                                <div>
                                                                    <label class="tatc-label">Jenis Bahan Ajar</label>
                                                                    <select name="file_type" class="tatc-select">
                                                                        <option value="PDF Training Manual" <?php echo ($item->file_type === 'PDF Training Manual') ? 'selected' : ''; ?>>PDF Training Manual (MTPM)</option>
                                                                        <option value="Slide Presentasi Kelas" <?php echo ($item->file_type === 'Slide Presentasi Kelas') ? 'selected' : ''; ?>>Slide Presentasi Kelas (PPT/PDF)</option>
                                                                        <option value="Panduan Praktik Hangar (Job Card)" <?php echo ($item->file_type === 'Panduan Praktik Hangar (Job Card)') ? 'selected' : ''; ?>>Panduan Praktik Hangar (Job Card)</option>
                                                                        <option value="Video Pembelajaran" <?php echo ($item->file_type === 'Video Pembelajaran') ? 'selected' : ''; ?>>Video Pembelajaran (MP4 / WebM / YouTube / Drive)</option>
                                                                    </select>
                                                                </div>
                                                                <div>
                                                                    <label class="tatc-label">Ganti File / Video (Opsional, Maks 2 GB)</label>
                                                                    <input type="file" name="repo_file" class="tatc-input" accept=".pdf,.ppt,.pptx,.doc,.docx,.mp4,.webm,.mov,.m4v,.ogg,.ogv,.zip,.png,.jpg,.jpeg">
                                                                </div>
                                                            </div>
                                                            <div class="tatc-form-grid mb-2">
                                                                <div>
                                                                    <label class="tatc-label">Link Video Pembelajaran (YouTube / Google Drive / Vimeo)</label>
                                                                    <input type="url" name="video_url" class="tatc-input" value="<?php echo s($item_vurl); ?>" placeholder="https://www.youtube.com/watch?v=...">
                                                                </div>
                                                                <div>
                                                                    <label class="tatc-label">Keterangan Materi</label>
                                                                    <input type="text" name="description" class="tatc-input" value="<?php echo s((string)$item->description); ?>">
                                                                </div>
                                                            </div>
                                                            <div class="d-flex justify-content-end gap-2">
                                                                <button type="button" class="tatc-btn-outline" style="padding:5px 10px; font-size:12px;" onclick="document.getElementById('editMat_<?php echo $item_id; ?>').style.display='none';">Batal</button>
                                                                <button type="submit" class="tatc-btn-red" style="padding:5px 12px; font-size:12px;">Simpan Perubahan Materi</button>
                                                            </div>
                                                        </form>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>

                                            <!-- ITEM QUIZ / UJIAN -->
                                            <?php foreach ($ch_exams as $cex): ?>
                                                <?php
                                                $q_count = $DB->count_records('amto_exam_questions', ['exam_id' => $cex->id]);
                                                ?>
                                                <div class="celoe-activity-card">
                                                    <div class="d-flex align-items-start gap-3" style="max-width: 680px;">
                                                        <div class="celoe-act-icon" style="background:#ffe4e6; color:#be123c;">
                                                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                                                        </div>
                                                        <div>
                                                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                                                <span style="font-size:10.5px; font-weight:800; color:#be123c; text-transform:uppercase; letter-spacing:0.04em;">
                                                                    QUIZ / UJIAN &bull; <?php echo s($cex->exam_code); ?>
                                                                </span>
                                                                <span class="tatc-doc-pill" style="margin:0; padding:2px 8px; font-size:10.5px; background:#fef3c7; color:#b45309; font-weight:700;"><?php echo $q_count; ?> Butir Soal</span>
                                                            </div>
                                                            <div style="font-size:14.5px; font-weight:700; color:#0f172a; margin-top:1px;">
                                                                <?php echo s($cex->title); ?>
                                                            </div>
                                                            <div style="font-size: 12px; color: #64748b; margin-top: 2px;">
                                                                Format: <?php echo s($cex->exam_type); ?> &bull;
                                                                Passing Grade: <strong><?php echo (int)$cex->passing_grade; ?>/100</strong> &bull;
                                                                Durasi: <strong><?php echo (int)$cex->duration_mins; ?> Menit</strong> &bull;
                                                                Deadline: <strong><?php echo s(amto_exam_close_label($cex)); ?> WIB</strong>
                                                                <?php if (amto_exam_is_past($cex)): ?>
                                                                    &bull; <?php echo amto_late_work_allowed($cex) ? 'Masih dibuka, pengerjaan terlambat' : 'Waktu habis'; ?>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    <?php if ($can_manage): ?>
                                                        <div class="d-flex flex-wrap gap-1 align-items-center">
                                                            <a href="/amto/ujian_logbook.php?tab=ujian&amp;manage_questions=<?php echo (int)$cex->id; ?>" class="tatc-btn-red" style="padding: 6px 12px; font-size: 12px;">
                                                                + Kelola Soal &amp; Gambar (<?php echo $q_count; ?>)
                                                            </a>
                                                            <a href="/amto/ujian_logbook.php?tab=hasil" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px;">
                                                                Cek Nilai
                                                            </a>
                                                            <a href="/amto/ujian_logbook.php?tab=ujian&amp;edit_exam=<?php echo (int)$cex->id; ?>" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px; color:#1d4ed8 !important; border-color:#bfdbfe; background:#eff6ff;">
                                                                Edit Quiz
                                                            </a>
                                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" style="display:inline;" onsubmit="return confirm('Nonaktifkan ujian ini dari <?php echo s($ch->chapter_no); ?>?');">
                                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                                <input type="hidden" name="action" value="delete_exam">
                                                                <input type="hidden" name="exam_id" value="<?php echo (int)$cex->id; ?>">
                                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                                <button type="submit" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px; color:#b91c1c !important; border-color:#fecaca; background:#fef2f2;">
                                                                    Hapus
                                                                </button>
                                                            </form>
                                                        </div>
                                                    <?php else: ?>
                                                        <?php if (amto_late_work_blocked($cex, true)): ?>
                                                            <span class="tatc-badge tatc-badge-rejected">Waktu habis, quiz tidak bisa dikerjakan</span>
                                                        <?php else: ?>
                                                            <a href="/amto/ujian_logbook.php?tab=ujian&amp;take_exam=<?php echo (int)$cex->id; ?>" class="tatc-btn-red" style="padding: 7px 14px; font-size: 12.5px;">
                                                                <?php echo amto_exam_is_past($cex) ? 'Kerjakan Quiz (Terlambat) &rarr;' : 'Kerjakan Quiz / Ujian &rarr;'; ?>
                                                            </a>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>

                                            <!-- ITEM ASSIGNMENT / PENUGASAN -->
                                            <?php foreach ($ch_assignments as $asg): ?>
                                                <?php
                                                $dl_ts = strtotime($asg->deadline_at);
                                                $is_expired = ($dl_ts && time() > $dl_ts);
                                                $sub_count = $DB->count_records('amto_assignment_submissions', ['assignment_id' => $asg->id]);
                                                ?>
                                                <div class="celoe-activity-card">
                                                    <div class="d-flex align-items-start gap-3" style="max-width: 680px;">
                                                        <div class="celoe-act-icon" style="background:#ede9fe; color:#6d28d9;">
                                                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M12 11v6"/><polyline points="9 14 12 11 15 14"/></svg>
                                                        </div>
                                                        <div>
                                                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                                                <span style="font-size:10.5px; font-weight:800; color:#6d28d9; text-transform:uppercase; letter-spacing:0.04em;">
                                                                    ASSIGNMENT / PENUGASAN
                                                                </span>
                                                                <span class="tatc-doc-pill" style="margin:0; padding:2px 8px; font-size:10.5px; <?php echo $is_expired ? 'background:#fee2e2; color:#b91c1c;' : 'background:#dcfce7; color:#15803d;'; ?> font-weight:700;">
                                                                    Deadline: <?php echo s($asg->deadline_at); ?> WIB <?php echo $is_expired ? (amto_late_work_allowed($asg) ? '(Terlambat, masih dibuka)' : '(Ditutup)') : '(Dibuka)'; ?>
                                                                </span>
                                                            </div>
                                                            <div style="font-size:14.5px; font-weight:700; color:#0f172a; margin-top:1px;">
                                                                <?php echo s($asg->title); ?>
                                                            </div>
                                                            <?php if (!empty($asg->description)): ?>
                                                                <div style="font-size: 12.5px; color: #475569; margin-top: 2px;">
                                                                    <?php echo s($asg->description); ?>
                                                                </div>
                                                            <?php endif; ?>
                                                            <div style="font-size: 11.5px; color: #64748b; margin-top: 3px;">
                                                                Passing Grade: <strong><?php echo (int)$asg->passing_grade; ?>/100</strong> &bull;
                                                                Terkumpul: <strong><?php echo $sub_count; ?> Peserta</strong>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                                        <?php if (!empty($asg->attachment_path)): ?>
                                                            <a href="/amto/download.php?type=assign&amp;id=<?php echo (int)$asg->id; ?>" target="_blank" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px;">
                                                                Unduh Soal
                                                            </a>
                                                        <?php endif; ?>
                                                        <?php if ($can_manage): ?>
                                                            <a href="/amto/ujian_logbook.php?tab=assignment&amp;view_assign=<?php echo (int)$asg->id; ?>" class="tatc-btn-red" style="padding: 6px 12px; font-size: 12px; background:#6d28d9;">
                                                                Cek Pengumpulan (<?php echo $sub_count; ?>)
                                                            </a>
                                                            <button type="button" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px; color:#1d4ed8 !important; border-color:#bfdbfe; background:#eff6ff;" onclick="var ea=document.getElementById('editAsg_<?php echo (int)$asg->id; ?>'); ea.style.display=(ea.style.display==='none'?'block':'none');">
                                                                Edit Deadline
                                                            </button>
                                                            <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" style="display:inline;" onsubmit="return confirm('Nonaktifkan assignment ini dari <?php echo s($ch->chapter_no); ?>?');">
                                                                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                                <input type="hidden" name="action" value="delete_assignment">
                                                                <input type="hidden" name="assign_id" value="<?php echo (int)$asg->id; ?>">
                                                                <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                                <button type="submit" class="tatc-btn-outline" style="padding: 6px 10px; font-size: 12px; color:#b91c1c !important; border-color:#fecaca; background:#fef2f2;">
                                                                    Hapus
                                                                </button>
                                                            </form>
                                                        <?php else: ?>
                                                            <?php if (amto_late_work_blocked($asg)): ?>
                                                                <span class="tatc-badge tatc-badge-rejected">Waktu habis, tugas tidak bisa dikumpulkan</span>
                                                            <?php else: ?>
                                                                <a href="/amto/ujian_logbook.php?tab=assignment&amp;submit_assign=<?php echo (int)$asg->id; ?>" class="tatc-btn-red" style="padding: 7px 14px; font-size: 12.5px; background:#6d28d9;">
                                                                    <?php echo $is_expired ? 'Kumpulkan Terlambat &rarr;' : 'Kerjakan &amp; Kumpulkan Tugas &rarr;'; ?>
                                                                </a>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>

                                                <?php if ($can_manage): ?>
                                                    <div id="editAsg_<?php echo (int)$asg->id; ?>" class="celoe-inline-drawer" style="display:none; background:#f5f3ff; border-color:#ddd6fe;">
                                                        <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>" enctype="multipart/form-data">
                                                            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                                            <input type="hidden" name="action" value="edit_assignment">
                                                            <input type="hidden" name="assign_id" value="<?php echo (int)$asg->id; ?>">
                                                            <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                                                            <div class="tatc-form-grid mb-2">
                                                                <div>
                                                                    <label class="tatc-label">Judul Assignment *</label>
                                                                    <input type="text" name="title" class="tatc-input" value="<?php echo s($asg->title); ?>" required>
                                                                </div>
                                                                <div>
                                                                    <label class="tatc-label">Setting Deadline (Tanggal &amp; Jam) *</label>
                                                                    <input type="datetime-local" name="deadline_at" class="tatc-input" value="<?php echo s(str_replace(' ', 'T', substr($asg->deadline_at, 0, 16))); ?>" required>
                                                                </div>
                                                                <div>
                                                                    <label class="tatc-label">Ganti Lampiran File/Gambar (Opsional)</label>
                                                                    <input type="file" name="repo_file" class="tatc-input">
                                                                </div>
                                                            </div>
                                                            <div class="mb-2">
                                                                <label class="tatc-label">Instruksi Penugasan</label>
                                                                <input type="text" name="description" class="tatc-input" value="<?php echo s((string)$asg->description); ?>">
                                                            </div>
                                                            <div class="mb-2">
                                                                <?php echo amto_render_allow_late_field((int)($asg->allow_late ?? 1)); ?>
                                                            </div>
                                                            <div class="d-flex justify-content-end gap-2">
                                                                <button type="button" class="tatc-btn-outline" style="padding:5px 10px; font-size:12px;" onclick="document.getElementById('editAsg_<?php echo (int)$asg->id; ?>').style.display='none';">Batal</button>
                                                                <button type="submit" class="tatc-btn-red" style="padding:5px 12px; font-size:12px; background:#6d28d9;">Simpan Perubahan &amp; Deadline</button>
                                                            </div>
                                                        </form>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ========================================================================= -->
            <!-- TAB 2: PRESENSI (PERTEMUAN 1-100 + JENIS SESI DROPDOWN + CATATAN TERPISAH) -->
            <!-- ========================================================================= -->
            <div id="celoeTabPane_presensi" style="display: <?php echo ($initial_ctab === 'presensi') ? 'block' : 'none'; ?>;">
                <div id="jadwalPresensiSection" class="celoe-white-canvas">
                    <div class="tatc-panel-header">
                        <div>
                            <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                                <span class="tatc-badge tatc-badge-approved">PRESENSI KEHADIRAN KELAS (CeLOE ATTENDANCE)</span>
                                <span class="tatc-doc-pill" style="margin:0;">Syarat Lulus CASR Part 147: Kehadiran &ge; 80%</span>
                                <span class="tatc-doc-pill" style="margin:0; background:#eff6ff; color:#1d4ed8; font-weight:700;">
                                    <?php echo count($recorded_meetings); ?> Pertemuan Tercatat
                                </span>
                            </div>
                            <h2 class="tatc-panel-title">
                                <?php echo $can_take_attendance ? 'Input & Riwayat Presensi Peserta (Hadir / Sakit / Alpa)' : 'Jadwal & Rekapitulasi Presensi Kehadiran Saya'; ?>
                            </h2>
                            <p class="tatc-panel-sub">
                                <?php if ($can_take_attendance): ?>
                                    Pilih <strong>Pertemuan (1 – 100)</strong>, tentukan <strong>Jenis Sesi</strong> serta catatan opsional, lalu pilih <strong>Dropdown Status Kehadiran (Hadir / Sakit / Alpa)</strong> untuk setiap peserta.
                                <?php else: ?>
                                    Rekaman status kehadiran Anda (<strong>Hadir</strong>, <strong>Sakit</strong>, atau <strong>Alpa</strong>) pada setiap pertemuan yang dicatat oleh Pengajar.
                                <?php endif; ?>
                            </p>
                        </div>

                        <?php if ($role !== 'student'): ?>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <!-- DROPDOWN 1: LIST PERTEMUAN YANG SUDAH TERCATAT -->
                            <div class="d-flex align-items-center gap-2" style="background:#fff1f2; border:1px solid #fecdd3; padding:5px 10px; border-radius:10px;">
                                <label style="font-size:12px; font-weight:800; color:#9f1239; margin:0; white-space:nowrap;">List Pertemuan:</label>
                                <select
                                    class="tatc-select"
                                    style="padding:5px 10px; font-size:12.5px; font-weight:700; min-width:215px; background:#ffffff; border-color:#fda4af;"
                                    onchange="if(this.value){ window.location.href='/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>&ctab=presensi&att_meet=' + encodeURIComponent(this.value) + '#jadwalPresensiSection'; }"
                                >
                                    <?php if (empty($recorded_meetings)): ?>
                                        <option value="">Belum ada pertemuan tercatat</option>
                                    <?php else: ?>
                                        <option value="" <?php echo !$is_existing_meet ? 'selected' : ''; ?> disabled>
                                            -- Cek Pertemuan Tercatat (<?php echo count($recorded_meetings); ?>) --
                                        </option>
                                        <?php foreach ($recorded_meetings as $m_no => $m_meta): ?>
                                            <option value="<?php echo (int)$m_no; ?>" <?php echo ($is_existing_meet && $sel_meet_no === (int)$m_no) ? 'selected' : ''; ?>>
                                                Pertemuan <?php echo (int)$m_no; ?> — <?php echo s($fmt_indo_date($m_meta['date'])); ?> (<?php echo s($m_meta['mode']); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>

                            <?php if ($can_take_attendance): ?>
                            <!-- DROPDOWN 2: BUAT / SET PERTEMUAN BARU (1 - 100) -->
                            <div class="d-flex align-items-center gap-2" style="background:#f0fdf4; border:1px solid #86efac; padding:5px 10px; border-radius:10px;">
                                <label style="font-size:12px; font-weight:800; color:#14532d; margin:0; white-space:nowrap;">Buat Pertemuan:</label>
                                <select
                                    class="tatc-select"
                                    style="padding:5px 10px; font-size:12.5px; font-weight:700; min-width:165px; background:#ffffff; border-color:#86efac;"
                                    onchange="if(this.value){ window.location.href='/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>&ctab=presensi&att_meet=' + encodeURIComponent(this.value) + '#jadwalPresensiSection'; }"
                                >
                                    <?php if ($is_existing_meet): ?>
                                        <option value="" selected disabled>+ Pilih Pertemuan Baru</option>
                                    <?php endif; ?>
                                    <?php for ($x = 1; $x <= 100; $x++): ?>
                                        <?php if (isset($recorded_meetings[$x])) { continue; } ?>
                                        <option value="<?php echo $x; ?>" <?php echo (!$is_existing_meet && $sel_meet_no === $x) ? 'selected' : ''; ?>>
                                            Pertemuan <?php echo $x; ?>
                                        </option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($role === 'student'): ?>
                        <?php
                        $my_uk = strtolower(trim($USER->username));
                        $my_stats = $att_stats_by_user[$my_uk] ?? ['Hadir' => 0, 'Sakit' => 0, 'Alpa' => 0, 'Total' => 0];
                        $my_pct = ($my_stats['Total'] > 0) ? (int)round(($my_stats['Hadir'] / $my_stats['Total']) * 100) : 100;
                        ?>
                        <div style="display:flex; flex-wrap:wrap; gap:12px; margin-bottom:16px; padding:12px 16px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; align-items:center; justify-content:space-between;">
                            <div class="d-flex flex-wrap gap-3 align-items-center">
                                <div><strong style="color:#15803d;">Hadir: <?php echo $my_stats['Hadir']; ?></strong> Pertemuan</div>
                                <div><strong style="color:#b45309;">Sakit: <?php echo $my_stats['Sakit']; ?></strong> Pertemuan</div>
                                <div><strong style="color:#b91c1c;">Alpa: <?php echo $my_stats['Alpa']; ?></strong> Pertemuan</div>
                                <div style="color:#475569;">Total Sesi Tercatat: <strong><?php echo count($recorded_meetings); ?> Pertemuan</strong></div>
                            </div>
                            <div>
                                Persentase Kehadiran Saya:
                                <span class="tatc-badge <?php echo ($my_pct >= 80) ? 'tatc-badge-approved' : 'tatc-badge-rejected'; ?>" style="font-size:13px; margin-left:6px;">
                                    <?php echo $my_pct; ?>% <?php echo ($my_pct >= 80) ? '(Memenuhi Syarat >= 80%)' : '(Kurang dari 80%)'; ?>
                                </span>
                            </div>
                        </div>

                        <div class="tatc-table-wrap">
                            <table class="tatc-table">
                                <thead>
                                    <tr>
                                        <th>Pertemuan</th>
                                        <th>Tanggal Pertemuan</th>
                                        <th>Jenis Sesi</th>
                                        <th>Catatan Pertemuan</th>
                                        <th>Dicatat Oleh</th>
                                        <th>Status Kehadiran Saya</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($recorded_meetings)): ?>
                                        <tr>
                                            <td colspan="6" style="text-align:center; padding:24px; color:#64748b;">
                                                Belum ada pertemuan yang diabsen oleh Pengajar pada kelas ini.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($recorded_meetings as $m_no => $m_meta): ?>
                                            <?php
                                            $my_row = $att_by_meet_user[$m_no][$my_uk] ?? null;
                                            $row_mode = $my_row && !empty($my_row->session_mode) ? $my_row->session_mode : $m_meta['mode'];
                                            $row_notes = $my_row && isset($my_row->session_notes) && trim((string)$my_row->session_notes) !== ''
                                                ? trim((string)$my_row->session_notes)
                                                : $m_meta['notes'];
                                            $is_online_mode = (stripos($row_mode, 'Online') !== false);
                                            ?>
                                            <tr>
                                                <td><strong style="color:#0f172a;">Pertemuan <?php echo (int)$m_no; ?></strong></td>
                                                <td>
                                                    <div style="font-weight:700; color:#0f172a;"><?php echo s($fmt_indo_date($m_meta['date'], true)); ?></div>
                                                    <div style="font-size:11.5px; color:#64748b;"><?php echo s($m_meta['date']); ?></div>
                                                </td>
                                                <td>
                                                    <span class="tatc-doc-pill" style="margin:0; font-weight:700; <?php echo $is_online_mode ? 'background:#ede9fe; color:#6d28d9;' : 'background:#e0f2fe; color:#0369a1;'; ?>">
                                                        <?php echo s($row_mode); ?>
                                                    </span>
                                                </td>
                                                <td style="font-size:12.5px; color:#475569;">
                                                    <?php echo $row_notes !== '' ? s($row_notes) : '<span style="color:#94a3b8;">-</span>'; ?>
                                                </td>
                                                <td><?php echo $my_row ? s($my_row->recorded_by) : s($m_meta['recorded_by']); ?></td>
                                                <td>
                                                    <?php if (!$my_row): ?>
                                                        <span class="tatc-doc-pill">Belum Tercatat</span>
                                                    <?php elseif ($my_row->status === 'Hadir'): ?>
                                                        <span class="tatc-badge tatc-badge-approved">Hadir</span>
                                                    <?php elseif ($my_row->status === 'Sakit'): ?>
                                                        <span class="tatc-badge tatc-badge-pending">Sakit</span>
                                                    <?php else: ?>
                                                        <span class="tatc-badge tatc-badge-rejected">Alpa</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <form method="post" action="/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>&amp;ctab=presensi&amp;att_meet=<?php echo (int)$sel_meet_no; ?>#jadwalPresensiSection">
                            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                            <input type="hidden" name="action" value="save_attendance">
                            <input type="hidden" name="target_class_id" value="<?php echo (int)$selected_class->id; ?>">
                            <input type="hidden" name="batch_code" value="<?php echo s($selected_class->batch_code); ?>">
                            <input type="hidden" name="meeting_no" value="<?php echo (int)$sel_meet_no; ?>">

                            <div style="padding:14px 18px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:12px; margin-bottom:14px;">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                    <div>
                                        <div class="d-flex align-items-center gap-2 flex-wrap">
                                            <strong style="color:#14532d; font-size:15.5px;">
                                                <?php echo s($sel_meet_label); ?>
                                            </strong>
                                            <?php if ($is_existing_meet): ?>
                                                <span class="tatc-doc-pill" style="margin:0; background:#dcfce7; color:#15803d; font-weight:700;">
                                                    Sudah Diabsen (<?php echo s($fmt_indo_date($active_meet_date)); ?>) &bull; Dapat Diedit
                                                </span>
                                            <?php else: ?>
                                                <span class="tatc-doc-pill" style="margin:0; background:#fef3c7; color:#b45309; font-weight:700;">
                                                    Pertemuan Baru (Belum Diabsen)
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="font-size:12px; color:#166534; margin-top:2px;">
                                            Instruktur Kelas: <strong><?php echo s($selected_class->instructor_name); ?></strong> &bull;
                                            Ruangan / Hangar: <strong><?php echo s($selected_class->room_location); ?></strong>
                                        </div>
                                    </div>
                                </div>

                                <div class="tatc-form-grid" style="grid-template-columns: minmax(165px, 200px) minmax(210px, 250px) 1fr; gap:12px;">
                                    <div>
                                        <label style="display:block; font-size:11.5px; font-weight:800; color:#14532d; margin-bottom:4px;">
                                            Tanggal Pertemuan *
                                        </label>
                                        <input
                                            type="date"
                                            name="session_date"
                                            class="tatc-input"
                                            style="padding:7px 10px; font-size:12.5px; background:#ffffff;"
                                            value="<?php echo s($active_meet_date); ?>"
                                            <?php echo !$can_take_attendance ? 'disabled' : ''; ?>
                                        >
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:11.5px; font-weight:800; color:#14532d; margin-bottom:4px;">
                                            Jenis Sesi Pelaksanaan *
                                        </label>
                                        <select
                                            name="session_mode"
                                            class="tatc-select"
                                            style="padding:7px 10px; font-size:12.5px; font-weight:700; background:#ffffff;"
                                            <?php echo !$can_take_attendance ? 'disabled' : ''; ?>
                                        >
                                            <option value="Tatap Muka (Teori)" <?php echo ($active_meet_mode === 'Tatap Muka (Teori)') ? 'selected' : ''; ?>>Tatap Muka (Teori)</option>
                                            <option value="Tatap Muka (Praktik)" <?php echo ($active_meet_mode === 'Tatap Muka (Praktik)') ? 'selected' : ''; ?>>Tatap Muka (Praktik)</option>
                                            <option value="Sesi Online" <?php echo ($active_meet_mode === 'Sesi Online') ? 'selected' : ''; ?>>Sesi Online</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:11.5px; font-weight:800; color:#14532d; margin-bottom:4px;">
                                            Catatan Pertemuan (Opsional)
                                        </label>
                                        <input
                                            type="text"
                                            name="session_notes"
                                            class="tatc-input"
                                            style="padding:7px 12px; font-size:12.5px; background:#ffffff;"
                                            placeholder="Tulis catatan materi / agenda khusus pertemuan ini bila ada..."
                                            value="<?php echo s($active_meet_notes); ?>"
                                            <?php echo !$can_take_attendance ? 'disabled' : ''; ?>
                                        >
                                    </div>
                                </div>
                            </div>

                            <div class="tatc-table-wrap">
                                <table class="tatc-table">
                                    <thead>
                                        <tr>
                                            <th>No. Reg &amp; Nama Peserta</th>
                                            <th>Instansi Peserta</th>
                                            <th>Riwayat Kehadiran per Pertemuan</th>
                                            <th>Total Kehadiran (%)</th>
                                            <th>Status Presensi (<?php echo s($sel_meet_label); ?>)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($class_participants)): ?>
                                            <tr>
                                                <td colspan="5" style="text-align:center; padding:24px; color:#64748b;">
                                                    Belum ada peserta berstatus Approved di kelas ini.
                                                </td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($class_participants as $cp): ?>
                                                <?php
                                                $p_uk = strtolower(trim($cp->username));
                                                $cur_att = $att_by_meet_user[$sel_meet_no][$p_uk] ?? null;
                                                $cur_st = $cur_att ? $cur_att->status : 'Hadir';
                                                $p_stats = $att_stats_by_user[$p_uk] ?? ['Hadir' => 0, 'Sakit' => 0, 'Alpa' => 0, 'Total' => 0];
                                                $p_pct = ($p_stats['Total'] > 0) ? (int)round(($p_stats['Hadir'] / $p_stats['Total']) * 100) : 100;
                                                ?>
                                                <tr>
                                                    <td>
                                                        <strong style="color:#0f172a; font-size:14px;"><?php echo s($cp->fullname); ?></strong>
                                                        <div style="font-size:11.5px; color:#64748b;">
                                                            <code><?php echo s($cp->username); ?></code> &bull; <strong style="color:#b91c1c;"><?php echo s($cp->registration_no); ?></strong>
                                                        </div>
                                                        <input type="hidden" name="att_username[<?php echo (int)$cp->userid; ?>]" value="<?php echo s($cp->username); ?>">
                                                        <input type="hidden" name="att_fullname[<?php echo (int)$cp->userid; ?>]" value="<?php echo s($cp->fullname); ?>">
                                                    </td>
                                                    <td style="font-size:12.5px; font-weight:600;"><?php echo s($cp->organization); ?></td>
                                                    <td>
                                                        <?php if (empty($recorded_meetings)): ?>
                                                            <span style="font-size:12px; color:#94a3b8;">Belum ada pertemuan tercatat</span>
                                                        <?php else: ?>
                                                            <div class="d-flex flex-wrap align-items-center gap-1 mb-1" style="font-size:11.5px;">
                                                                <span class="tatc-doc-pill" style="margin:0; background:#dcfce7; color:#15803d; font-weight:700;">Hadir: <?php echo $p_stats['Hadir']; ?></span>
                                                                <span class="tatc-doc-pill" style="margin:0; background:#fef3c7; color:#b45309; font-weight:700;">Sakit: <?php echo $p_stats['Sakit']; ?></span>
                                                                <span class="tatc-doc-pill" style="margin:0; background:#fee2e2; color:#b91c1c; font-weight:700;">Alpa: <?php echo $p_stats['Alpa']; ?></span>
                                                            </div>
                                                            <select class="tatc-select" style="padding:4px 8px; font-size:11.5px; max-width:225px; background:#f8fafc;" onchange="if(this.value){ window.location.href='/amto/repository.php?class_id=<?php echo (int)$selected_class->id; ?>&ctab=presensi&att_meet=' + encodeURIComponent(this.value) + '#jadwalPresensiSection'; }">
                                                                <option value="">Detail Riwayat Pertemuan (<?php echo count($recorded_meetings); ?>)</option>
                                                                <?php foreach ($recorded_meetings as $m_no => $m_meta): ?>
                                                                    <?php
                                                                    $short_dt = $fmt_indo_date($m_meta['date']);
                                                                    $m_rec = $att_by_meet_user[$m_no][$p_uk] ?? null;
                                                                    $st_lbl = $m_rec ? $m_rec->status : 'Belum Tercatat';
                                                                    ?>
                                                                    <option value="<?php echo (int)$m_no; ?>">
                                                                        Pertemuan <?php echo (int)$m_no; ?> (<?php echo s($short_dt); ?>): <?php echo s($st_lbl); ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="tatc-badge <?php echo ($p_pct >= 80) ? 'tatc-badge-approved' : 'tatc-badge-rejected'; ?>">
                                                            <?php echo $p_pct; ?>% (<?php echo $p_stats['Hadir']; ?>/<?php echo $p_stats['Total']; ?> Pertemuan)
                                                        </span>
                                                    </td>
                                                    <td style="min-width:175px;">
                                                        <?php if ($can_take_attendance): ?>
                                                            <select name="att_status[<?php echo (int)$cp->userid; ?>]" class="tatc-select tatc-att-dropdown" style="padding:7px 12px; font-weight:700; font-size:13px;">
                                                                <option value="Hadir" <?php echo ($cur_st === 'Hadir') ? 'selected' : ''; ?>>Hadir</option>
                                                                <option value="Sakit" <?php echo ($cur_st === 'Sakit') ? 'selected' : ''; ?>>Sakit</option>
                                                                <option value="Alpa" <?php echo ($cur_st === 'Alpa') ? 'selected' : ''; ?>>Alpa</option>
                                                            </select>
                                                        <?php else: ?>
                                                            <span class="tatc-badge <?php echo ($cur_st === 'Hadir') ? 'tatc-badge-approved' : (($cur_st === 'Sakit') ? 'tatc-badge-pending' : 'tatc-badge-rejected'); ?>">
                                                                <?php echo s($cur_st); ?> (Read-Only)
                                                            </span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>

                            <?php if ($can_take_attendance && !empty($class_participants)): ?>
                                <div class="d-flex justify-content-end gap-2 mt-3">
                                    <button type="button" class="tatc-btn-outline" onclick="document.querySelectorAll('.tatc-att-dropdown').forEach(function(s){ s.value='Hadir'; });">
                                        Set Semua Hadir
                                    </button>
                                    <button type="submit" class="tatc-btn-red" style="background:#15803d;">
                                        Simpan Presensi <?php echo s($sel_meet_label); ?>
                                    </button>
                                </div>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ========================================================================= -->
            <!-- TAB 3: PARTICIPANTS (INSTRUKTUR & DAFTAR PESERTA KELAS)                    -->
            <!-- ========================================================================= -->
            <div id="celoeTabPane_participants" style="display: <?php echo ($initial_ctab === 'participants') ? 'block' : 'none'; ?>;">
                <div class="celoe-white-canvas">
                    <div class="tatc-panel-header">
                        <div>
                            <h2 class="tatc-panel-title">Enrolled Users &amp; Instruktur Kelas</h2>
                            <p class="tatc-panel-sub">Daftar pengajar pengampu dan peserta aktif pada kelas <strong><?php echo s($course_full_code); ?></strong>.</p>
                        </div>
                        <span class="tatc-badge tatc-badge-ongoing"><?php echo count($class_participants) + 1; ?> Anggota Kelas</span>
                    </div>

                    <div class="tatc-table-wrap">
                        <table class="tatc-table">
                            <thead>
                                <tr>
                                    <th>Nama Lengkap</th>
                                    <th>Peran (Roles)</th>
                                    <th>No. Registrasi / ID</th>
                                    <th>Instansi</th>
                                    <th>Kehadiran Kelas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>
                                        <strong style="color:#0f172a;"><?php echo s($selected_class->instructor_name); ?></strong>
                                        <div style="font-size:11.5px; color:#64748b;">Pengampu Utama Kelas</div>
                                    </td>
                                    <td><span class="tatc-badge tatc-badge-ongoing">Teacher / Instruktur AMTO</span></td>
                                    <td><code>INSTRUKTUR-TATC</code></td>
                                    <td>TATC Telkom University</td>
                                    <td><span class="tatc-doc-pill" style="margin:0;">Pengajar</span></td>
                                </tr>
                                <?php foreach ($class_participants as $cp): ?>
                                    <?php
                                    $p_uk = strtolower(trim($cp->username));
                                    $p_stats = $att_stats_by_user[$p_uk] ?? ['Hadir' => 0, 'Sakit' => 0, 'Alpa' => 0, 'Total' => 0];
                                    $p_pct = ($p_stats['Total'] > 0) ? (int)round(($p_stats['Hadir'] / $p_stats['Total']) * 100) : 100;
                                    ?>
                                    <tr>
                                        <td>
                                            <strong style="color:#0f172a;"><?php echo s($cp->fullname); ?></strong>
                                            <div style="font-size:11.5px; color:#64748b;">Username: <code><?php echo s($cp->username); ?></code></div>
                                        </td>
                                        <td><span class="tatc-badge tatc-badge-approved">Student / Peserta</span></td>
                                        <td><strong style="color:#b91c1c;"><?php echo s($cp->registration_no); ?></strong></td>
                                        <td><?php echo s($cp->organization); ?></td>
                                        <td>
                                            <span class="tatc-badge <?php echo ($p_pct >= 80) ? 'tatc-badge-approved' : 'tatc-badge-rejected'; ?>">
                                                <?php echo $p_pct; ?>% (<?php echo $p_stats['Hadir']; ?>/<?php echo $p_stats['Total']; ?> Sesi)
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ========================================================================= -->
            <!-- TAB 4: GRADES (REKAP NILAI QUIZ/UJIAN & ASSIGNMENT KELAS INI)             -->
            <!-- ========================================================================= -->
            <div id="celoeTabPane_grades" style="display: <?php echo ($initial_ctab === 'grades') ? 'block' : 'none'; ?>;">
                <div class="celoe-white-canvas">
                    <div class="tatc-panel-header">
                        <div>
                            <h2 class="tatc-panel-title">User Report &amp; Rekapitulasi Nilai Kelas</h2>
                            <p class="tatc-panel-sub">Ringkasan capaian nilai Quiz/Ujian CBT dan Assignment pada kelas <strong><?php echo s($course_full_code); ?></strong>.</p>
                        </div>
                        <a href="/amto/ujian_logbook.php?tab=hasil" class="tatc-btn-outline" style="padding:7px 14px; font-size:12.5px;">
                            Buka Transkrip Lengkap &rarr;
                        </a>
                    </div>

                    <div class="tatc-table-wrap">
                        <table class="tatc-table">
                            <thead>
                                <tr>
                                    <th>Kategori Aktivitas</th>
                                    <th>Nama Item Penilaian</th>
                                    <th>Bab Silabus</th>
                                    <th>Passing Grade</th>
                                    <th><?php echo ($role === 'student') ? 'Nilai Saya' : 'Partisipasi / Rata-Rata'; ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($class_exams) && empty($class_assignments)): ?>
                                    <tr>
                                        <td colspan="5" style="text-align:center; padding:24px; color:#64748b;">
                                            Belum ada item penilaian (Quiz atau Assignment) pada kelas ini.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($class_exams as $g_ex): ?>
                                        <?php
                                        $ex_res_rows = $DB->get_records_select(
                                            'amto_exam_results',
                                            "exam_id = :eid AND LOWER(status) NOT IN ('void', 'voided')",
                                            ['eid' => $g_ex->id]
                                        );
                                        $my_ex_score = null;
                                        $sum_sc = 0;
                                        $cnt_sc = 0;
                                        foreach ($ex_res_rows as $rr) {
                                            $sum_sc += (int)$rr->score;
                                            $cnt_sc++;
                                            if ((int)$rr->userid === (int)$USER->id || strcasecmp(trim($rr->username), trim($USER->username)) === 0) {
                                                $my_ex_score = (int)$rr->score;
                                            }
                                        }
                                        ?>
                                        <tr>
                                            <td><span class="tatc-doc-pill" style="margin:0; background:#ffe4e6; color:#be123c; font-weight:700;">QUIZ / UJIAN</span></td>
                                            <td><strong><?php echo s($g_ex->title); ?></strong> <span style="color:#64748b; font-size:12px;">(<?php echo s($g_ex->exam_code); ?>)</span></td>
                                            <td><?php echo s($g_ex->chapter_no ?? 'Bab 1'); ?></td>
                                            <td><?php echo (int)$g_ex->passing_grade; ?> / 100</td>
                                            <td>
                                                <?php if ($role === 'student'): ?>
                                                    <?php if ($my_ex_score === null): ?>
                                                        <span class="tatc-doc-pill" style="margin:0;">Belum Dikerjakan</span>
                                                    <?php else: ?>
                                                        <span class="tatc-badge <?php echo ($my_ex_score >= (int)$g_ex->passing_grade) ? 'tatc-badge-approved' : 'tatc-badge-rejected'; ?>">
                                                            <?php echo $my_ex_score; ?> / 100
                                                        </span>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <strong><?php echo $cnt_sc; ?> Peserta</strong>
                                                    <?php if ($cnt_sc > 0): ?>
                                                        <span style="color:#64748b; font-size:12px;">(Rata-rata: <?php echo (int)round($sum_sc / $cnt_sc); ?>)</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>

                                    <?php foreach ($class_assignments as $g_asg): ?>
                                        <?php
                                        $asg_subs = $DB->get_records('amto_assignment_submissions', ['assignment_id' => $g_asg->id]);
                                        $my_sub = null;
                                        foreach ($asg_subs as $sb) {
                                            if ((int)$sb->userid === (int)$USER->id || strcasecmp(trim($sb->username), trim($USER->username)) === 0) {
                                                $my_sub = $sb;
                                            }
                                        }
                                        ?>
                                        <tr>
                                            <td><span class="tatc-doc-pill" style="margin:0; background:#ede9fe; color:#6d28d9; font-weight:700;">ASSIGNMENT</span></td>
                                            <td><strong><?php echo s($g_asg->title); ?></strong></td>
                                            <td><?php echo s($g_asg->chapter_no ?? 'Bab 1'); ?></td>
                                            <td><?php echo (int)$g_asg->passing_grade; ?> / 100</td>
                                            <td>
                                                <?php if ($role === 'student'): ?>
                                                    <?php if (!$my_sub): ?>
                                                        <span class="tatc-doc-pill" style="margin:0;">Belum Dikumpulkan</span>
                                                    <?php elseif ($my_sub->score === null): ?>
                                                        <span class="tatc-badge tatc-badge-pending">Menunggu Dinilai</span>
                                                    <?php else: ?>
                                                        <span class="tatc-badge <?php echo ((int)$my_sub->score >= (int)$g_asg->passing_grade) ? 'tatc-badge-approved' : 'tatc-badge-rejected'; ?>">
                                                            <?php echo (int)$my_sub->score; ?> / 100
                                                        </span>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <strong><?php echo count($asg_subs); ?> Terkumpul</strong>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ========================================================================= -->
            <!-- TAB 5: COMPETENCIES (STANDAR KOMPETENSI CASR PART 147 NO. 147D-19)        -->
            <!-- ========================================================================= -->
            <div id="celoeTabPane_competencies" style="display: <?php echo ($initial_ctab === 'competencies') ? 'block' : 'none'; ?>;">
                <div class="celoe-white-canvas">
                    <div class="tatc-panel-header">
                        <div>
                            <h2 class="tatc-panel-title">Course Competencies — DGCA CASR Part 147 (AMTO 147D-19)</h2>
                            <p class="tatc-panel-sub">Indikator pemenuhan kompetensi wajib untuk penerbitan Certificate of Recognition pada kelas ini.</p>
                        </div>
                        <a href="/amto/sertifikat.php" class="tatc-btn-red" style="padding:7px 14px; font-size:12.5px;">
                            Cek Kelayakan Sertifikat &rarr;
                        </a>
                    </div>

                    <div class="tatc-stats-grid" style="margin-bottom:0;">
                        <div class="tatc-stat-card">
                            <div>
                                <div class="tatc-stat-label">1. Kehadiran Tatap Muka &amp; Praktik</div>
                                <div class="tatc-stat-value" style="font-size:18px; color:#15803d;">Minimal &ge; 80%</div>
                                <div style="font-size:12px; color:#64748b; margin-top:4px;">Wajib tercatat Hadir pada sesi pertemuan kelas</div>
                            </div>
                        </div>
                        <div class="tatc-stat-card">
                            <div>
                                <div class="tatc-stat-label">2. Evaluasi Teori &amp; Quiz CBT</div>
                                <div class="tatc-stat-value" style="font-size:18px; color:#1d4ed8;">Passing Grade &ge; 75</div>
                                <div style="font-size:12px; color:#64748b; margin-top:4px;">Standar kelulusan ujian CASR Part 147</div>
                            </div>
                        </div>
                        <div class="tatc-stat-card">
                            <div>
                                <div class="tatc-stat-label">3. Practical Logbook &amp; Assignment</div>
                                <div class="tatc-stat-value" style="font-size:18px; color:#6d28d9;">Terverifikasi</div>
                                <div style="font-size:12px; color:#64748b; margin-top:4px;">Tugas kelas &amp; logbook hangar disetujui Instruktur</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </main>
    </div>

    <script>
    function celoeSwitchTab(tabName) {
        var tabs = ['course', 'presensi', 'participants', 'grades', 'competencies'];
        for (var i = 0; i < tabs.length; i++) {
            var t = tabs[i];
            var pane = document.getElementById('celoeTabPane_' + t);
            var btn = document.getElementById('celoeTabBtn_' + t);
            if (pane) {
                pane.style.display = (t === tabName) ? 'block' : 'none';
            }
            if (btn) {
                if (t === tabName) {
                    btn.classList.add('is-active');
                } else {
                    btn.classList.remove('is-active');
                }
            }
        }
    }

    function celoeToggleSidebar(open) {
        var sb = document.getElementById('celoeCourseSidebar');
        var btn = document.getElementById('celoeOpenSidebarBtn');
        if (!sb || !btn) return;
        if (open) {
            sb.classList.remove('is-collapsed');
            btn.style.display = 'none';
        } else {
            sb.classList.add('is-collapsed');
            btn.style.display = 'inline-flex';
        }
    }

    function celoeToggleMenuBox(boxId) {
        var el = document.getElementById(boxId);
        if (!el) return;
        el.style.display = (el.style.display === 'none') ? 'block' : 'none';
    }

    function celoeEnsureTopicOpen(cid) {
        var body = document.getElementById('celoeSecBody_' + cid);
        if (body && body.style.display === 'none') {
            body.style.display = 'block';
        }
    }

    function celoeToggleTopicBody(cid) {
        var body = document.getElementById('celoeSecBody_' + cid);
        var icon = document.getElementById('celoeSecIcon_' + cid);
        if (!body) return;
        var isHidden = (body.style.display === 'none');
        body.style.display = isHidden ? 'block' : 'none';
        if (icon) {
            icon.style.transform = isHidden ? 'rotate(0deg)' : 'rotate(-90deg)';
        }
    }

    function celoeToggleAllSections(btn) {
        var isCollapsed = (btn.getAttribute('data-collapsed') === '1');
        var bodies = document.querySelectorAll('.celoe-sec-body-item');
        for (var i = 0; i < bodies.length; i++) {
            bodies[i].style.display = isCollapsed ? 'block' : 'none';
        }
        btn.setAttribute('data-collapsed', isCollapsed ? '0' : '1');
        var txt = document.getElementById('celoeCollapseAllTxt');
        if (txt) {
            txt.textContent = isCollapsed ? 'Collapse all' : 'Expand all';
        }
    }

    function celoeScrollTo(targetId) {
        var el = document.getElementById(targetId);
        if (el) {
            setTimeout(function() {
                el.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }, 60);
        }
    }

    function celoeGoToSection(secId, cid) {
        celoeSwitchTab('course');
        if (cid) {
            celoeEnsureTopicOpen(cid);
        }
        celoeScrollTo(secId);
    }

    function celoeToggleVideoPlayer(modId) {
        var wrap = document.getElementById('videoPlayerWrap_' + modId);
        var btn = document.getElementById('videoToggleBtn_' + modId);
        var vid = document.getElementById('videoEl_' + modId);
        var ifr = document.getElementById('videoIframe_' + modId);
        if (!wrap) return;
        var isHidden = (wrap.style.display === 'none' || wrap.style.display === '');
        if (isHidden) {
            wrap.style.display = 'block';
            if (ifr && !ifr.getAttribute('src')) {
                ifr.setAttribute('src', ifr.getAttribute('data-src') || '');
            }
            if (btn) btn.textContent = 'Tutup Video';
        } else {
            wrap.style.display = 'none';
            if (vid && typeof vid.pause === 'function') {
                vid.pause();
            }
            if (ifr) {
                ifr.setAttribute('src', '');
            }
            if (btn) btn.textContent = 'Putar Video';
        }
    }

    (function() {
        function checkHashForPresensi() {
            if (window.location.hash === '#jadwalPresensiSection') {
                celoeSwitchTab('presensi');
            }
        }
        checkHashForPresensi();
        window.addEventListener('hashchange', checkHashForPresensi);
    })();
    </script>

<?php else: ?>
    <!-- LEVEL 1: TAMPILAN KOTAK-KOTAK KELAS SAYA (COURSE CARDS ALA CeLOE LMS TELKOM UNIVERSITY) -->
    <div class="tatc-hero">
        <div>
            <div class="tatc-hero-badge">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                <span>CASR Part 147 &bull; My Courses &amp; Training Syllabus</span>
            </div>
            <h1>
                <?php
                if ($role === 'admin') {
                    echo 'Daftar Kelas & Manajemen Silabus Materi AMTO';
                } else if ($role === 'instructor') {
                    echo 'Kelas Mengajar & Silabus Materi Instruktur';
                } else {
                    echo 'Kelas & Materi Saya';
                }
                ?>
            </h1>
            <p>
                Pilih salah satu kotak kelas pelatihan di bawah ini untuk melihat detail <strong>Silabus Pembelajaran (Bab 1, Bab 2, dst.)</strong>, mengunduh materi kelas, serta melihat jadwal Assessment / Kuis pada kelas tersebut.
            </p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($can_manage): ?>
                <a href="/amto/jadwal.php" class="tatc-btn-outline" style="background:#ffffff; color:#b91c1c !important; border:none; font-weight:700;">
                    <span>+ Buat Kelas / Jadwal Baru</span>
                </a>
            <?php else: ?>
                <a href="/amto/jadwal.php" class="tatc-btn-outline" style="background: rgba(255,255,255,0.15); color:#fff !important; border-color: rgba(255,255,255,0.3);">
                    <span>Lihat Jadwal Pelatihan</span>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($notice_msg !== ''): ?>
        <div class="alert alert-<?php echo $notice_type; ?> mb-4" style="border-radius:12px; font-size:14px;">
            <?php echo $notice_msg; ?>
        </div>
    <?php endif; ?>

    <div class="tatc-panel">
        <div class="tatc-panel-header">
            <div>
                <h2 class="tatc-panel-title">Daftar Kelas Pelatihan Aktif</h2>
                <p class="tatc-panel-sub">Klik pada kotak kelas untuk membuka halaman Silabus (Bab 1, Bab 2, Materi &amp; Assessment).</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="/amto/repository.php?cat=all" class="<?php echo ($cat_filter === 'all') ? 'tatc-btn-red' : 'tatc-btn-outline'; ?>" style="padding:6px 13px; font-size:12px;">Semua Kelas (<?php echo count($schedules); ?>)</a>
                <a href="/amto/repository.php?cat=Basic License" class="<?php echo ($cat_filter === 'Basic License') ? 'tatc-btn-red' : 'tatc-btn-outline'; ?>" style="padding:6px 13px; font-size:12px;">Basic License</a>
                <a href="/amto/repository.php?cat=Type Rating" class="<?php echo ($cat_filter === 'Type Rating') ? 'tatc-btn-red' : 'tatc-btn-outline'; ?>" style="padding:6px 13px; font-size:12px;">Type Rating</a>
                <a href="/amto/repository.php?cat=Mandatory" class="<?php echo ($cat_filter === 'Mandatory') ? 'tatc-btn-red' : 'tatc-btn-outline'; ?>" style="padding:6px 13px; font-size:12px;">Mandatory</a>
            </div>
        </div>

        <?php
        $filtered_classes = [];
        foreach ($schedules as $sc) {
            if ($cat_filter !== 'all' && stripos($sc->category_type, $cat_filter) === false) {
                continue;
            }
            $filtered_classes[] = $sc;
        }
        ?>

        <?php if (empty($filtered_classes)): ?>
            <div class="text-center py-5">
                <div style="font-weight: 800; color: #0f172a; font-size: 16px; margin-bottom: 6px;">
                    Belum Ada Kelas Pelatihan yang Tersedia
                </div>
                <p class="text-muted mb-0" style="font-size: 13.5px;">
                    <?php if ($can_manage): ?>
                        Silakan buat jadwal/kelas terlebih dahulu di menu <strong>Program &amp; Jadwal</strong> agar kotak kelas muncul di sini.
                    <?php else: ?>
                        Saat ini belum ada kelas pelatihan aktif yang dibuka oleh Admin AMTO.
                    <?php endif; ?>
                </p>
            </div>
        <?php else: ?>
            <div class="celoe-course-grid">
                <?php foreach ($filtered_classes as $cls): ?>
                    <?php
                    $chap_total = 0;
                    foreach ($all_chapters as $ch) {
                        if ((int)$ch->schedule_id === (int)$cls->id ||
                            strcasecmp(trim($ch->batch_code), trim($cls->batch_code)) === 0) {
                            $chap_total++;
                        }
                    }
                    $mod_count = 0;
                    foreach ($all_modules as $m) {
                        if (strcasecmp(trim($m->batch_code), trim($cls->batch_code)) === 0 ||
                            strcasecmp(trim($m->batch_code), 'Semua Batch') === 0) {
                            $mod_count++;
                        }
                    }
                    $assess_count = 0;
                    foreach ($all_exams as $ex) {
                        if (strcasecmp(trim($ex->batch_code), trim($cls->batch_code)) === 0 ||
                            stripos($cls->category_type, $ex->category_type) !== false ||
                            stripos($ex->category_type, $cls->category_type) !== false) {
                            $assess_count++;
                        }
                    }
                    ?>
                    <div class="celoe-course-card<?php echo $can_delete_class ? ' has-menu' : ''; ?>">
                    <a href="/amto/repository.php?class_id=<?php echo (int)$cls->id; ?>" class="celoe-course-card-link">
                        <div>
                            <div class="celoe-card-banner">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="celoe-card-code"><?php echo s($cls->category_type); ?> &bull; <?php echo s($cls->batch_code); ?></span>
                                    <span class="tatc-badge tatc-badge-approved" style="font-size: 10.5px; padding: 3px 9px;">Kelas Aktif</span>
                                </div>
                                <h3 class="celoe-card-title"><?php echo s($cls->program_name); ?></h3>
                                <div class="celoe-card-mode"><?php echo s($cls->training_mode); ?></div>
                            </div>

                            <div class="celoe-card-body">
                                <div class="celoe-meta-list">
                                    <div class="celoe-meta-item">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#b91c1c" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                        <span>Instruktur: <strong><?php echo s($cls->instructor_name); ?></strong></span>
                                    </div>
                                    <div class="celoe-meta-item">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#b91c1c" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                                        <span>Ruangan / Hangar: <strong><?php echo s($cls->room_location); ?></strong></span>
                                    </div>
                                    <div class="celoe-meta-item">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#b91c1c" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                        <span>Periode: <strong><?php echo s($cls->start_date); ?> s/d <?php echo s($cls->end_date); ?></strong></span>
                                    </div>
                                </div>

                                <div class="celoe-syllabus-pills">
                                    <span class="tatc-doc-pill" style="margin:0; background:#f1f5f9; color:#334155; font-weight:700;">
                                        <?php echo $chap_total; ?> Bab Silabus
                                    </span>
                                    <span class="tatc-doc-pill" style="margin:0; background:#f1f5f9; color:#334155; font-weight:700;">
                                        <?php echo $mod_count; ?> Materi Modul
                                    </span>
                                    <span class="tatc-doc-pill" style="margin:0; <?php echo $assess_count > 0 ? 'background:#fef3c7; color:#b45309; font-weight:700;' : 'background:#f1f5f9; color:#64748b;'; ?>">
                                        <?php echo $assess_count > 0 ? $assess_count . ' Assessment Aktif' : 'Belum Ada Assessment'; ?>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="celoe-card-footer">
                            <span style="font-size: 12px; color: #64748b; font-weight: 600;">
                                <?php echo s($cls->schedule_time); ?>
                            </span>
                            <span style="font-size: 13px; color: #b91c1c; font-weight: 800;">
                                <?php echo $can_manage ? 'Kelola Silabus &rarr;' : 'Buka Silabus &rarr;'; ?>
                            </span>
                        </div>
                    </a>
                        <?php if ($can_delete_class): ?>
                            <div class="celoe-card-menu">
                                <button type="button" class="celoe-card-menu-btn" aria-haspopup="true" aria-expanded="false" aria-label="Menu kelas <?php echo s($cls->program_name); ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="12" cy="19" r="1.8"/></svg>
                                </button>
                                <div class="celoe-card-menu-dropdown" role="menu">
                                    <form method="post" action="/amto/repository.php" onsubmit="return confirm('Hapus kelas <?php echo s($cls->program_name); ?> (<?php echo s($cls->batch_code); ?>) dari daftar?');">
                                        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                                        <input type="hidden" name="action" value="delete_class">
                                        <input type="hidden" name="sched_id" value="<?php echo (int)$cls->id; ?>">
                                        <button type="submit" class="celoe-card-menu-delete" role="menuitem">Hapus kelas</button>
                                    </form>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($can_delete_class): ?>
            <script>
            (function () {
                function closeMenus(except) {
                    document.querySelectorAll('.celoe-card-menu.open').forEach(function (menu) {
                        if (menu !== except) {
                            menu.classList.remove('open');
                            var card = menu.closest('.celoe-course-card');
                            if (card) card.classList.remove('menu-open');
                            var btn = menu.querySelector('.celoe-card-menu-btn');
                            if (btn) btn.setAttribute('aria-expanded', 'false');
                        }
                    });
                }
                document.addEventListener('click', function (event) {
                    var btn = event.target.closest('.celoe-card-menu-btn');
                    if (btn) {
                        event.preventDefault();
                        event.stopPropagation();
                        var menu = btn.closest('.celoe-card-menu');
                        var willOpen = !menu.classList.contains('open');
                        closeMenus(menu);
                        menu.classList.toggle('open', willOpen);
                        var card = menu.closest('.celoe-course-card');
                        if (card) card.classList.toggle('menu-open', willOpen);
                        btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                        return;
                    }
                    if (!event.target.closest('.celoe-card-menu')) {
                        closeMenus(null);
                    }
                });
                document.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape') closeMenus(null);
                });
            })();
            </script>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

</div>

<?php
echo $OUTPUT->footer();
