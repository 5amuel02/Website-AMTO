import bcrypt from 'bcryptjs';
import crypto from 'node:crypto';
import nodemailer from 'nodemailer';
import { db } from '../../../lib/db.js';
import { body, buildCorsHeaders, fail, ok, SECURITY_HEADERS } from '../../../lib/http.js';
import { clearSession, getSession, requireAuth, setSession } from '../../../lib/auth.js';
import { ADMIN_ROLES, READ_ONLY_ADMIN_EMAILS, READ_ONLY_ADMIN_ROLES, TABLES } from '../../../lib/tables.js';
import { saveFile } from '../../../lib/upload.js';
import { checkRateLimit, getClientIp } from '../../../lib/rateLimit.js';

const connection = () => db();

async function tableColumns(table) {
  const [rows] = await connection().query(`SHOW COLUMNS FROM \`${table}\``);
  return new Set(rows.map(r => r.Field));
}

function normalizeRole(role) {
  const map = {
    SUPER_ADMIN: 'SUPERADMIN',
    SUPERADMIN: 'SUPERADMIN',
    ADMIN: 'ADMIN',
    QA: 'ADMIN',
    R06_QA: 'ADMIN',
    MANAGEMENT: 'ADMIN',
    MANAJEMEN: 'ADMIN',
    R08_MANAGEMENT: 'ADMIN',
    TRAININGMANAGER: 'ADMIN',
    R04_TM: 'ADMIN',
    CERTOFFICER: 'ADMIN',
    R05_CERT: 'ADMIN',
    INSTRUCTOR: 'INSTRUKTUR',
    INSTRUKTUR: 'INSTRUKTUR',
    ASSESSOR: 'INSTRUKTUR',
    R03_ASSESSOR: 'INSTRUKTUR',
    PARTICIPANT: 'PESERTA',
    PESERTA: 'PESERTA',
  };
  return map[String(role || '').toUpperCase()] || 'PESERTA';
}

function resolveAmtoRole(subject) {
  if (!subject) return 'R01_PESERTA';
  const email = String(subject.email || '').trim().toLowerCase();
  const rawRole = String(subject.amto_role || subject.resolved_role?.split(',')[0] || subject.role || '').trim().toUpperCase();

  if (['btardjani81@gmail.com', 'qa@tatc.id', 'umismd@gmail.com', 'asfriyantot@gmail.com', 'indset69@gmail.com'].includes(email) || ['QA', 'R06_QA'].includes(rawRole)) return 'R06_QA';
  if (['anggarusdinar@telkomuniversity.ac.id', 'manajemen@tatc.id', 'management@tatc.id'].includes(email) || ['MANAGEMENT', 'MANAJEMEN', 'R08_MANAGEMENT'].includes(rawRole)) return 'R08_MANAGEMENT';
  if (['emacdef@telkomuniversity.ac.id', 'juhandi@gmail.com', 'tm@tatc.id'].includes(email) || ['TRAININGMANAGER', 'R04_TM'].includes(rawRole)) return 'R04_TM';
  if (['imanjanuar44@gmail.com', 'cert@tatc.id'].includes(email) || ['CERTOFFICER', 'R05_CERT'].includes(rawRole)) return 'R05_CERT';
  if (email === 'assessor@tatc.id' || ['ASSESSOR', 'R03_ASSESSOR'].includes(rawRole)) return 'R03_ASSESSOR';
  if (email === 'admin@tatc.id' || ['SUPERADMIN', 'SUPER_ADMIN', 'R07_ADMIN_IT'].includes(rawRole)) return 'R07_ADMIN_IT';
  if (normalizeRole(rawRole) === 'ADMIN') return 'R04_TM';
  if (normalizeRole(rawRole) === 'INSTRUKTUR') return 'R02_INSTRUKTUR';
  return 'R01_PESERTA';
}

function isReadOnlyAuditSession(subject) {
  if (!subject) return false;
  if (subject.read_only_audit === true) return true;
  const email = String(subject.email || '').trim().toLowerCase();
  const rawRole = String(subject.amto_role || subject.role || '').trim().toUpperCase();
  return READ_ONLY_ADMIN_EMAILS.includes(email) || READ_ONLY_ADMIN_ROLES.includes(rawRole);
}

function maskNik(nik) {
  const clean = String(nik || '').trim();
  if (clean.length <= 6) return '*'.repeat(Math.max(4, clean.length));
  return clean.slice(0, 4) + '*'.repeat(clean.length - 7) + clean.slice(-3);
}

function maskPhone(phone) {
  const clean = String(phone || '').trim();
  if (clean.length <= 5) return '*'.repeat(Math.max(4, clean.length));
  return clean.slice(0, 4) + '*'.repeat(clean.length - 6) + clean.slice(-2);
}

function maskEmail(email) {
  const parts = String(email || '').trim().split('@');
  if (parts.length !== 2) return '***';
  const [local, domain] = parts;
  return local.slice(0, Math.min(2, local.length)) + '***@' + domain;
}

/**
 * Penegakan Kebijakan Keamanan SCP-06 (Quality Assurance Read-Only Audit) &
 * SCP-07 (Manajemen Read-Only Executive): mencegah operasi tulis/mutasi data (POST/PUT/DELETE).
 */
function assertNotReadOnlyAdmin(session) {
  if (isReadOnlyAuditSession(session)) {
    const amtoRole = resolveAmtoRole(session);
    const label = amtoRole === 'R06_QA' ? 'Quality Assurance (R06 - SCP-06)' : 'Manajemen (R08 - SCP-07)';
    throw {
      message: `Akses Ditolak (${label}): Akun ini bersifat Read-Only Audit dan tidak diizinkan menambah, mengubah, menyetujui, atau menghapus data operasional.`,
      status: 403,
    };
  }
}

function hasStrongPassword(password) {
  return password.length >= 12
    && /[a-z]/.test(password)
    && /[A-Z]/.test(password)
    && /\d/.test(password)
    && /[^A-Za-z0-9\s]/.test(password);
}

const USERNAME_TO_EMAIL_MAP = {
  peserta: 'peserta@tatc.id',
  instruktur: 'instruktur@tatc.id',
  assessor: 'assessor@tatc.id',
  ema: 'emacdef@telkomuniversity.ac.id',
  juhandi: 'juhandi@gmail.com',
  trainingmanager: 'juhandi@gmail.com',
  tm: 'juhandi@gmail.com',
  'tm@tatc.id': 'juhandi@gmail.com',
  imanjm: 'imanjanuar44@gmail.com',
  certofficer: 'imanjanuar44@gmail.com',
  'cert@tatc.id': 'imanjanuar44@gmail.com',
  'beng tardjani': 'btardjani81@gmail.com',
  bengtardjani: 'btardjani81@gmail.com',
  qa: 'btardjani81@gmail.com',
  'qa@tatc.id': 'btardjani81@gmail.com',
  umi: 'umismd@gmail.com',
  teguh: 'asfriyantot@gmail.com',
  indra: 'indset69@gmail.com',
  admin: 'admin@tatc.id',
  anggarusdinar: 'anggarusdinar@telkomuniversity.ac.id',
  management: 'anggarusdinar@telkomuniversity.ac.id',
  manajemen: 'anggarusdinar@telkomuniversity.ac.id',
  'manajemen@tatc.id': 'anggarusdinar@telkomuniversity.ac.id',
};

const OFFICIAL_TATC_AUTO_PROVISION = {
  'emacdef@telkomuniversity.ac.id': { pass: 'emacdef12345', role: 'ADMIN' },
  'juhandi@gmail.com': { pass: 'Juhandi12345', role: 'ADMIN', oldEmail: 'tm@tatc.id' },
  'imanjanuar44@gmail.com': { pass: 'Imanjanuar12345', role: 'ADMIN', oldEmail: 'cert@tatc.id' },
  'btardjani81@gmail.com': { pass: 'Btardjani12345', role: 'ADMIN', oldEmail: 'qa@tatc.id' },
  'umismd@gmail.com': { pass: 'Umi12345', role: 'ADMIN' },
  'asfriyantot@gmail.com': { pass: 'Teguhasfriyanto12345', role: 'ADMIN' },
  'indset69@gmail.com': { pass: 'Idra12345', role: 'ADMIN' },
  'anggarusdinar@telkomuniversity.ac.id': { pass: 'anggarusdinar12345', role: 'ADMIN', oldEmail: 'manajemen@tatc.id' },
};

async function findUserByEmail(emailOrUsername) {
  const pool = connection();
  const raw = String(emailOrUsername || '').trim().toLowerCase();
  const email = USERNAME_TO_EMAIL_MAP[raw] || raw;
  try {
    let [rows] = await pool.query('SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1', [email]);
    if (!rows[0] && OFFICIAL_TATC_AUTO_PROVISION[email]) {
      const cfg = OFFICIAL_TATC_AUTO_PROVISION[email];
      const hash = await bcrypt.hash(cfg.pass, 10);
      if (cfg.oldEmail) {
        await pool.query(
          `UPDATE users SET email = ?, password_hash = ?, role = ?, status = 'ACTIVE' WHERE LOWER(email) = ?`,
          [email, hash, cfg.role, cfg.oldEmail]
        ).catch(() => {});
        [rows] = await pool.query('SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1', [email]);
      }
      if (!rows[0]) {
        await pool.query(
          `INSERT INTO users (email, password_hash, role, status, email_verified_at, created_at, updated_at)
           VALUES (?, ?, ?, 'ACTIVE', NOW(), NOW(), NOW())`,
          [email, hash, cfg.role]
        ).catch(() => {});
        [rows] = await pool.query('SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1', [email]);
      }
    }
    if (!rows[0]) return null;
    return rows[0];
  } catch {
    try {
      const [rows] = await pool.query(`SELECT u.*, GROUP_CONCAT(r.code ORDER BY r.code SEPARATOR ',') AS resolved_role
        FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id
        WHERE LOWER(u.email)=? GROUP BY u.id LIMIT 1`, [email]);
      return rows[0] || null;
    } catch {
      return null;
    }
  }
}

async function profileFor(user) {
  const pool = connection();
  if (normalizeRole(user.role) === 'PESERTA') {
    const [rows] = await pool.query('SELECT id, participant_number, full_name, phone, status FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1', [user.email]);
    return rows[0] || null;
  }
  if (normalizeRole(user.role) === 'INSTRUKTUR') {
    let rows = []; try { [rows] = await pool.query('SELECT id, full_name, phone, status, availability_json FROM instructors WHERE email = ? AND deleted_at IS NULL LIMIT 1', [user.email]); } catch { [rows] = await pool.query('SELECT id, full_name, phone, status FROM instructors WHERE email = ? AND deleted_at IS NULL LIMIT 1', [user.email]); }
    return rows[0] || null;
  }
  return null;
}

async function login(request) {
  const ip = getClientIp(request);
  const rl = checkRateLimit(`login:${ip}`, 10, 60);
  if (!rl.allowed) return fail(`Terlalu banyak percobaan login. Silakan tunggu ${rl.retryAfter} detik.`, 429);

  const data = await body(request);
  const email = String(data.email || '').trim().toLowerCase();
  const password = String(data.password || '');
  if (!email || !password) return fail('Email dan kata sandi wajib diisi.', 422);
  const user = await findUserByEmail(email);
  if (!user) return fail('Email atau kata sandi salah.', 401);
  if (user.status && !['ACTIVE', 'active'].includes(user.status)) return fail('Akun tidak aktif.', 403);
  if (user.lockout_until && new Date(user.lockout_until).getTime() > Date.now()) return fail('Akun sedang dikunci sementara.', 429);
  const valid = await bcrypt.compare(password, user.password_hash || '');
  if (!valid) {
    if ('failed_login_attempts' in user) {
      const attempts = Number(user.failed_login_attempts || 0) + 1;
      if (attempts >= 5) await connection().query('UPDATE users SET failed_login_attempts=?, lockout_until=DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE id=?', [attempts, user.id]);
      else await connection().query('UPDATE users SET failed_login_attempts=? WHERE id=?', [attempts, user.id]);
    }
    return fail('Email atau kata sandi salah.', 401);
  }
  const role = normalizeRole(user.role || user.resolved_role?.split(',')[0]);
  if (role === 'PESERTA' && 'email_verified_at' in user && !user.email_verified_at) return fail('Silakan verifikasi email terlebih dahulu.', 403);
  if ('last_login_at' in user) await connection().query('UPDATE users SET last_login_at=NOW(), failed_login_attempts=0, lockout_until=NULL WHERE id=?', [user.id]);
  const amtoRole = resolveAmtoRole(user);
  const readOnlyAudit = isReadOnlyAuditSession(user);
  const safe = { id: user.id, email: user.email, role, amto_role: amtoRole, read_only_audit: readOnlyAudit, status: user.status, name: user.name || null };
  await setSession(safe);
  return ok({ user: safe, profile: await profileFor(user) }, 'Login berhasil.');
}

async function dashboard() {
  await requireAuth(ADMIN_ROLES);
  const pool = connection();
  const queries = [
    pool.query("SELECT COUNT(*) total FROM participants WHERE deleted_at IS NULL").catch(() => [[{ total: 0 }]]),
    pool.query("SELECT COUNT(*) total FROM batches WHERE status='ACTIVE' AND deleted_at IS NULL").catch(() => [[{ total: 0 }]]),
    pool.query("SELECT COUNT(*) total FROM instructors WHERE status='ACTIVE' AND deleted_at IS NULL").catch(() => [[{ total: 0 }]])
  ];
  const [[p], [b], [i]] = await Promise.all(queries);
  return ok({ stats: { total_participants: Number(p[0]?.total || 0), active_batches: Number(b[0]?.total || 0), total_instructors: Number(i[0]?.total || 0) }, recent_activities: [] });
}

async function generic(path, request, params) {
  const table = TABLES[path];
  if (!table) return fail('Endpoint tidak ditemukan.', 404);
  const method = request.method;
  const isPublicCms = path.startsWith('cms/') && method === 'GET';
  let session = null;
  if (!isPublicCms) {
    session = await requireAuth(ADMIN_ROLES);
    if (method !== 'GET') {
      assertNotReadOnlyAdmin(session);
    }
  }
  const pool = connection();
  const cols = await tableColumns(table);
  const id = params.get('id');

  if (path === 'users') {
    if (method === 'GET') {
      const [rows] = await pool.query('SELECT id,email,role,status,last_login_at,created_at FROM users ORDER BY created_at DESC');
      return ok(rows);
    }
    if (method === 'DELETE' && session?.role !== 'SUPERADMIN') return fail('Hanya Superadmin yang boleh menghapus akun.', 403);
  }

  if (path === 'exam_results') {
    if (method === 'GET' && params.get('batch_id') && params.get('exam_id')) {
      const batchId = Number(params.get('batch_id'));
      const examId = Number(params.get('exam_id'));
      const [rows] = await pool.query(
        `SELECT bp.participant_id, p.full_name, p.participant_number, er.id as result_id, er.score, COALESCE(er.status, 'PENDING') as status, er.exam_date, er.notes 
         FROM batch_participants bp 
         JOIN participants p ON p.id = bp.participant_id 
         LEFT JOIN exam_results er ON er.participant_id = p.id AND er.exam_id = ? 
         WHERE bp.batch_id = ? AND p.deleted_at IS NULL 
         ORDER BY p.full_name`,
        [examId, batchId]
      );
      return ok(rows);
    }
  }

  if (path === 'cms/news' && method === 'GET' && params.get('slug')) {
    const [rows] = await pool.query('SELECT * FROM cms_news WHERE slug = ? LIMIT 1', [params.get('slug')]);
    return rows[0] ? ok(rows[0]) : fail('Berita tidak ditemukan.', 404);
  }

  // ── Sessions: custom GET (with JOINs) + POST (with instructors) + DELETE (cascade child records) ──
  if (path === 'sessions') {
    if (method === 'GET') {
      if (id) {
        const [rows] = await pool.query(
          `SELECT s.*, b.name batch_name, m.name module_name, r.name room_name,
                  (SELECT GROUP_CONCAT(si2.instructor_id ORDER BY si2.instructor_id SEPARATOR ',')
                   FROM session_instructors si2 WHERE si2.session_id = s.id) as instructor_ids,
                  (SELECT GROUP_CONCAT(i2.full_name ORDER BY i2.full_name SEPARATOR ', ')
                   FROM session_instructors si2 JOIN instructors i2 ON i2.id = si2.instructor_id
                   WHERE si2.session_id = s.id) as instructor_names
           FROM sessions s
           JOIN batches b ON b.id = s.batch_id
           LEFT JOIN modules m ON m.id = s.module_id
           LEFT JOIN rooms r ON r.id = s.room_id
           WHERE s.id = ? LIMIT 1`, [id]
        );
        return rows[0] ? ok(rows[0]) : fail('Data tidak ditemukan.', 404);
      }
      const [rows] = await pool.query(
        `SELECT s.*, b.name batch_name, m.name module_name, r.name room_name,
                (SELECT GROUP_CONCAT(i2.full_name ORDER BY i2.full_name SEPARATOR ', ')
                 FROM session_instructors si2 JOIN instructors i2 ON i2.id = si2.instructor_id
                 WHERE si2.session_id = s.id) as instructor_names
         FROM sessions s
         JOIN batches b ON b.id = s.batch_id
         LEFT JOIN modules m ON m.id = s.module_id
         LEFT JOIN rooms r ON r.id = s.room_id
         ORDER BY s.session_date DESC, s.start_time DESC`
      );
      return ok(rows);
    }

    if (method === 'POST' || method === 'PUT') {
      const data = await body(request);
      const clean = {};
      const sessionCols = new Set(['batch_id', 'module_id', 'room_id', 'title', 'session_date', 'start_time', 'end_time', 'status']);
      for (const [key, value] of Object.entries(data)) {
        if (sessionCols.has(key)) clean[key] = value === '' ? null : value;
      }
      if (!Object.keys(clean).length) return fail('Tidak ada field yang dapat disimpan.', 422);

      const instructorIds = Array.isArray(data.instructors) ? data.instructors.map(Number).filter(Boolean) : [];

      if (method === 'POST' && !id) {
        const keys = Object.keys(clean);
        const [r] = await pool.query(
          `INSERT INTO sessions (${keys.map(k => `\`${k}\``).join(',')}) VALUES (${keys.map(() => '?').join(',')})`,
          keys.map(k => clean[k])
        );
        const newId = r.insertId;
        if (instructorIds.length) {
          const vals = instructorIds.map(iid => [newId, iid]);
          await pool.query('INSERT IGNORE INTO session_instructors (session_id, instructor_id) VALUES ?', [vals]);
        }
        return ok({ id: newId }, 'Sesi berhasil dibuat.');
      }

      const target = id || data.id;
      if (!target) return fail('ID wajib diisi.', 422);
      const keys = Object.keys(clean);
      await pool.query(
        `UPDATE sessions SET ${keys.map(k => `\`${k}\`=?`).join(',')} WHERE id=?`,
        [...keys.map(k => clean[k]), target]
      );
      // Sync instructors
      await pool.query('DELETE FROM session_instructors WHERE session_id=?', [target]);
      if (instructorIds.length) {
        const vals = instructorIds.map(iid => [Number(target), iid]);
        await pool.query('INSERT IGNORE INTO session_instructors (session_id, instructor_id) VALUES ?', [vals]);
      }
      return ok({ id: target }, 'Sesi berhasil diperbarui.');
    }

    if (method === 'DELETE') {
      if (!id) return fail('ID wajib diisi.', 422);
      // SEC-05: Larangan Hard-Delete pada rekam presensi & sesi akademik — gunakan Soft-Delete / Void (status = 'CANCELLED')
      if (cols.has('deleted_at')) {
        await pool.query("UPDATE sessions SET status='CANCELLED', deleted_at=NOW() WHERE id=?", [id]);
      } else {
        await pool.query("UPDATE sessions SET status='CANCELLED' WHERE id=?", [id]);
      }
      return ok({ id, status: 'CANCELLED' }, 'Sesi berhasil dibatalkan (Soft-Delete / Void SEC-05) tanpa menghapus rekam histori presensi.');
    }
  }

  if (path === 'participants' && method === 'GET') {
    if (id) {
      const [rows] = await pool.query(`SELECT * FROM \`participants\` WHERE id=? LIMIT 1`, [id]);
      return rows[0] ? ok(rows[0]) : fail('Data tidak ditemukan.', 404);
    }
    const search = params.get('search')?.trim();
    let sql = `
      SELECT p.*,
        (SELECT GROUP_CONCAT(CONCAT(prog.name, ' (', b.name, ')') SEPARATOR ', ')
         FROM batch_participants bp
         JOIN batches b ON b.id = bp.batch_id
         JOIN programs prog ON prog.id = b.program_id
         WHERE bp.participant_id = p.id AND b.deleted_at IS NULL) as enrolled_programs
      FROM \`participants\` p
    `;
    const values = [];
    const where = ['p.deleted_at IS NULL'];
    if (search) {
      where.push(`(p.full_name LIKE ? OR p.participant_number LIKE ? OR p.email LIKE ? OR p.phone LIKE ?)`);
      values.push(`%${search}%`, `%${search}%`, `%${search}%`, `%${search}%`);
    }
    sql += ' WHERE ' + where.join(' AND ') + ' ORDER BY p.id DESC';
    const [rows] = await pool.query(sql, values);
    return ok(rows);
  }

  if (method === 'GET') {
    let resultRows = [];
    if (id) {
      const [rows] = await pool.query(`SELECT * FROM \`${table}\` WHERE id=? LIMIT 1`, [id]);
      if (!rows[0]) return fail('Data tidak ditemukan.', 404);
      resultRows = rows;
    } else {
      const search = params.get('search')?.trim();
      const allowedSearch = ['full_name', 'name', 'email', 'code', 'participant_number', 'title', 'certificate_number'];
      let sql = `SELECT * FROM \`${table}\``;
      const values = [];
      const where = [];
      if (cols.has('deleted_at')) where.push('deleted_at IS NULL');
      if (search) {
        const fields = allowedSearch.filter(f => cols.has(f));
        if (fields.length) { where.push(`(${fields.map(f => `\`${f}\` LIKE ?`).join(' OR ')})`); fields.forEach(() => values.push(`%${search}%`)); }
      }
      const publicRead = isPublicCms || params.get('public') === 'true';
      if (publicRead && cols.has('status')) where.push('status=\'PUBLISHED\'');
      if (where.length) sql += ' WHERE ' + where.join(' AND ');
      sql += ' ORDER BY id DESC';
      const limit = Math.min(Math.max(Number(params.get('limit') || 50), 1), 100);
      const page = Math.max(Number(params.get('page') || 1), 1);
      sql += ' LIMIT ? OFFSET ?'; values.push(limit, (page - 1) * limit);
      const [rows] = await pool.query(sql, values);
      resultRows = rows;
    }

    if (path.startsWith('cms/')) {
      resultRows.forEach(r => {
        if (r.logo_url && !r.logo_url.startsWith('/') && !r.logo_url.startsWith('http')) r.logo_url = '/uploads/' + r.logo_url;
        if (r.image_url && !r.image_url.startsWith('/') && !r.image_url.startsWith('http')) r.image_url = '/uploads/' + r.image_url;
      });
    }

    return id ? ok(resultRows[0]) : ok(resultRows);
  }

  const data = await body(request);

  if (path === 'exam_results' && method === 'POST' && Array.isArray(data.results)) {
    const examId = Number(data.exam_id);
    const examDate = data.exam_date || new Date().toISOString().split('T')[0];
    for (const item of data.results) {
      const participantId = Number(item.participant_id);
      if (!participantId) continue;
      const score = item.score === '' || item.score === null || item.score === undefined ? null : Number(item.score);
      const status = item.status || 'PENDING';
      const notes = item.notes || null;
      await pool.query(
        `INSERT INTO exam_results (exam_id, participant_id, score, status, exam_date, notes) 
         VALUES (?, ?, ?, ?, ?, ?) 
         ON DUPLICATE KEY UPDATE score=VALUES(score), status=VALUES(status), exam_date=VALUES(exam_date), notes=VALUES(notes)`,
        [examId, participantId, score, status, examDate, notes]
      );
    }
    return ok(null, 'Nilai ujian berhasil disimpan.');
  }

  if (method === 'POST' || method === 'PUT') {
    const clean = {};
    for (const [key, value] of Object.entries(data)) if (cols.has(key) && key !== 'id' && key !== 'created_at' && key !== 'updated_at' && key !== 'deleted_at') clean[key] = value === '' ? null : value;

    if (data.logo && typeof data.logo.arrayBuffer === 'function') {
      clean.logo_url = await saveFile(data.logo, 'uploads');
    }
    if (data.image && typeof data.image.arrayBuffer === 'function') {
      clean.image_url = await saveFile(data.image, 'uploads');
    }

    if (path === 'users' && clean.password) { clean.password_hash = await bcrypt.hash(clean.password, 12); delete clean.password; }
    if (path === 'users') {
      if (clean.role) clean.role = normalizeRole(clean.role);
      if (clean.role && ['SUPERADMIN', 'ADMIN'].includes(clean.role) && session?.role !== 'SUPERADMIN') {
        return fail('Hanya Superadmin yang berwenang menetapkan role Admin atau Superadmin.', 403);
      }
      const targetId = id || clean.id;
      if (targetId && session?.role !== 'SUPERADMIN') {
        const [targetUser] = await pool.query('SELECT role FROM users WHERE id = ? LIMIT 1', [targetId]);
        if (targetUser[0] && ['SUPERADMIN', 'ADMIN'].includes(normalizeRole(targetUser[0].role))) {
          return fail('Hanya Superadmin yang berwenang mengubah data akun Administrator.', 403);
        }
      }
    }

    if (path === 'certificates' && method === 'POST') {
      if (!clean.certificate_number) clean.certificate_number = `TATC-${Date.now()}-${Math.floor(1000 + Math.random() * 9000)}`;
      if (!clean.verification_code) clean.verification_code = crypto.randomBytes(8).toString('hex').toUpperCase();
      if (!clean.issue_date) clean.issue_date = new Date().toISOString().split('T')[0];
      if (!clean.status) clean.status = 'VALID';
    }

    // Prevent duplicate email when creating a new participant
    if (path === 'participants' && method === 'POST' && !id && clean.email) {
      const emailToCheck = String(clean.email).trim().toLowerCase();
      const [existing] = await pool.query('SELECT id FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1', [emailToCheck]);
      if (existing.length > 0) return fail('Email peserta sudah terdaftar.', 409);
    }

    if (!Object.keys(clean).length) return fail('Tidak ada field yang dapat disimpan.', 422);
    if (method === 'POST' && !id) {
      const keys = Object.keys(clean); const vals = keys.map(k => clean[k]);
      const [r] = await pool.query(`INSERT INTO \`${table}\` (${keys.map(k => `\`${k}\``).join(',')}) VALUES (${keys.map(() => '?').join(',')})`, vals);
      return ok({ id: r.insertId, certificate_number: clean.certificate_number, verification_code: clean.verification_code }, 'Data berhasil dibuat.');
    }
    const target = id || clean.id;
    if (!target) return fail('ID wajib diisi.', 422);
    const keys = Object.keys(clean); const vals = keys.map(k => clean[k]);
    await pool.query(`UPDATE \`${table}\` SET ${keys.map(k => `\`${k}\`=?`).join(',')} WHERE id=?`, [...vals, target]);
    return ok({ id: target }, 'Data berhasil diperbarui.');
  }

  if (method === 'DELETE') {
    if (!id) return fail('ID wajib diisi.', 422);
    // SEC-05: Perlindungan integritas rekam akademik & sertifikasi dari penghapusan permanen (Hard-Delete)
    if (path === 'certificates') {
      await pool.query("UPDATE `certificates` SET status='REVOKED' WHERE id=?", [id]);
      return ok({ id, status: 'REVOKED' }, 'Sertifikat berhasil dicabut/dibatalkan (REVOKED - SEC-05).');
    }
    if (path === 'exam_results') {
      return fail('Penghapusan permanen nilai ujian dilarang berdasarkan kebijakan integritas akademik (SEC-05).', 403);
    }
    if (path === 'exams') {
      const [resCount] = await pool.query('SELECT COUNT(*) AS total FROM exam_results WHERE exam_id=?', [id]);
      if (Number(resCount[0]?.total || 0) > 0 && !cols.has('deleted_at')) {
        return fail('Ujian yang telah memiliki rekam nilai peserta tidak dapat dihapus permanen (SEC-05).', 409);
      }
    }
    if (cols.has('deleted_at')) {
      await pool.query(`UPDATE \`${table}\` SET deleted_at=NOW()${cols.has('status') ? ", status='INACTIVE'" : ''} WHERE id=?`, [id]);
    } else if (cols.has('status')) {
      await pool.query(`UPDATE \`${table}\` SET status='INACTIVE' WHERE id=?`, [id]);
    } else {
      await pool.query(`DELETE FROM \`${table}\` WHERE id=?`, [id]);
    }
    return ok(null, 'Data berhasil dinonaktifkan/dihapus sesuai kebijakan Soft-Delete (SEC-05).');
  }
  return fail('Method tidak didukung.', 405);
}

const ALLOWED_REGISTER_CLASSES = new Set([
  'Reguler',
  'Matrikulasi Akademik',
  'Matrikulasi Experience',
]);

async function register(request) {
  const ip = getClientIp(request);
  const rl = checkRateLimit(`register:${ip}`, 5, 900);
  if (!rl.allowed) return fail(`Terlalu banyak percobaan pendaftaran. Silakan tunggu ${rl.retryAfter} detik.`, 429);

  const data = await body(request);
  const email = String(data.email || '').trim().toLowerCase();
  const password = String(data.password || '');
  const confirmPassword = data.confirm_password !== undefined ? String(data.confirm_password) : null;
  const name = String(data.name || '').trim();
  const phone = data.phone !== undefined ? String(data.phone || '').trim() : '';
  const classType = data.class_type !== undefined ? String(data.class_type || '').trim() : '';

  if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return fail('Email valid wajib diisi.', 422);
  if (!hasStrongPassword(password)) return fail('Kata sandi harus minimal 12 karakter dan mengandung huruf kecil, huruf besar, angka, serta simbol.', 422);
  if (confirmPassword !== null && confirmPassword !== password) return fail('Sandi dan Ulang Sandi tidak cocok.', 422);
  if (!name) return fail('Nama panjang wajib diisi.', 422);
  if (data.phone !== undefined && !/^[0-9+\-\s()]{8,20}$/.test(phone)) return fail('Nomor telepon tidak valid (8–20 digit).', 422);
  if (data.class_type !== undefined && !ALLOWED_REGISTER_CLASSES.has(classType)) return fail('Pilihan kelas tidak valid.', 422);

  const exists = await findUserByEmail(email); if (exists) return fail('Email sudah terdaftar.', 409);

  let paymentProofUrl = null;
  if (data.payment_proof && typeof data.payment_proof.arrayBuffer === 'function' && data.payment_proof.size > 0) {
    paymentProofUrl = await saveFile(data.payment_proof, 'payments');
  }

  const hash = await bcrypt.hash(password, 12); const pool = connection();
  const cols = await tableColumns('users');
  const payload = { email, password_hash: hash, role: 'PESERTA', status: 'ACTIVE' };

  let verifyToken = null;
  if (cols.has('email_verified_at')) {
    payload.email_verified_at = null;
    verifyToken = crypto.randomBytes(32).toString('hex');
    if (cols.has('verification_token')) payload.verification_token = verifyToken;
  }

  const keys = Object.keys(payload).filter(k => cols.has(k));
  const [r] = await pool.query(`INSERT INTO users (${keys.map(k => `\`${k}\``).join(',')}) VALUES (${keys.map(() => '?').join(',')})`, keys.map(k => payload[k]));

  const participantNumber = `P${Date.now().toString().slice(-6)}${Math.floor(Math.random() * 1000)}`;
  const participantCols = await tableColumns('participants');
  const participantPayload = {
    participant_number: participantNumber,
    full_name: name,
    email,
    status: 'ACTIVE',
  };
  if (phone && participantCols.has('phone')) participantPayload.phone = phone;
  if (classType && participantCols.has('class_type')) participantPayload.class_type = classType;
  if (paymentProofUrl && participantCols.has('payment_proof_url')) participantPayload.payment_proof_url = paymentProofUrl;

  const participantKeys = Object.keys(participantPayload).filter(k => participantCols.has(k));
  await pool.query(
    `INSERT INTO participants (${participantKeys.map(k => `\`${k}\``).join(',')}) VALUES (${participantKeys.map(() => '?').join(',')})`,
    participantKeys.map(k => participantPayload[k])
  );

  if (verifyToken) {
    try {
      const transporter = nodemailer.createTransport({
        host: process.env.SMTP_HOST,
        port: Number(process.env.SMTP_PORT),
        secure: Number(process.env.SMTP_PORT),
        connectionTimeout: 5000,
        greetingTimeout: 5000,
        socketTimeout: 5000,
        auth: {
          user: process.env.SMTP_USER,
          pass: process.env.SMTP_PASS,
        },
      });

      const frontendUrl = process.env.FRONTEND_URL;
      const verifyUrl = `${frontendUrl}/verify-email?token=${verifyToken}`;

      const mailPromise = transporter.sendMail({
        from: process.env.SMTP_FROM,
        to: email,
        subject: 'Verifikasi Email Anda - TATC',
        html: `
          <div style="font-family: sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #ddd; border-radius: 8px;">
            <h2 style="color: #dc2626;">Selamat Datang di TATC!</h2>
            <p>Terima kasih telah mendaftar. Silakan klik tombol di bawah ini untuk memverifikasi alamat email Anda agar Anda bisa masuk (login):</p>
            <div style="text-align: center; margin: 30px 0;">
              <a href="${verifyUrl}" style="background-color: #dc2626; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;">Verifikasi Email Saya</a>
            </div>
            <p style="color: #666; font-size: 0.9em;">Jika tombol tidak berfungsi, salin tautan berikut ke browser Anda: <br/> <a href="${verifyUrl}">${verifyUrl}</a></p>
            <p style="color: #999; font-size: 0.8em; margin-top: 30px;">TATC Web App - Mohon jangan balas email ini.</p>
          </div>
        `
      });
      const timeoutPromise = new Promise((_, reject) => setTimeout(() => reject(new Error('Jaringan memblokir koneksi email (Timeout 5s)')), 5000));
      await Promise.race([mailPromise, timeoutPromise]);
    } catch (emailErr) {
      console.error("Gagal mengirim email verifikasi:", emailErr);
    }
  }

  return ok({ id: r.insertId }, 'Registrasi berhasil. Silakan cek kotak masuk email Anda (termasuk folder Spam) untuk memverifikasi akun Anda sebelum Log In.');
}

async function forgotPassword(request) {
  const ip = getClientIp(request);
  const rl = checkRateLimit(`forgot:${ip}`, 3, 900);
  if (!rl.allowed) return fail(`Terlalu banyak permintaan reset kata sandi. Silakan tunggu ${rl.retryAfter} detik.`, 429);

  const data = await body(request); const email = String(data.email || '').trim().toLowerCase();
  if (!email) return fail('Email wajib diisi.', 422);
  const user = await findUserByEmail(email);
  // Always return a generic response to avoid account enumeration.
  if (user) {
    const token = crypto.randomBytes(32).toString('hex');
    const cols = await tableColumns('users');
    const pool = connection();
    if (cols.has('reset_token')) await pool.query('UPDATE users SET reset_token=? WHERE id=?', [token, user.id]);
    if (cols.has('reset_token_expires_at')) await pool.query('UPDATE users SET reset_token_expires_at=DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE id=?', [user.id]);

    // Kirim email berisi link reset password
    try {
      const transporter = nodemailer.createTransport({
        host: process.env.SMTP_HOST,
        port: Number(process.env.SMTP_PORT),
        secure: Number(process.env.SMTP_PORT) === 465,
        connectionTimeout: 5000,
        greetingTimeout: 5000,
        socketTimeout: 5000,
        auth: {
          user: process.env.SMTP_USER,
          pass: process.env.SMTP_PASS,
        },
      });

      const frontendUrl = process.env.FRONTEND_URL;
      const resetUrl = `${frontendUrl}/reset-password?token=${token}`;

      const mailPromise = transporter.sendMail({
        from: process.env.SMTP_FROM,
        to: email,
        subject: 'Reset Kata Sandi Anda - TATC',
        html: `
          <div style="font-family: sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #ddd; border-radius: 8px;">
            <h2 style="color: #dc2626;">Reset Kata Sandi</h2>
            <p>Kami menerima permintaan untuk mengatur ulang kata sandi akun TATC Anda. Klik tombol di bawah ini untuk melanjutkan:</p>
            <div style="text-align: center; margin: 30px 0;">
              <a href="${resetUrl}" style="background-color: #dc2626; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;">Reset Kata Sandi Saya</a>
            </div>
            <p style="color: #666; font-size: 0.9em;">Tautan ini akan kedaluwarsa dalam <strong>30 menit</strong>.</p>
            <p style="color: #666; font-size: 0.9em;">Jika tombol tidak berfungsi, salin tautan berikut ke browser Anda: <br/> <a href="${resetUrl}">${resetUrl}</a></p>
            <p style="color: #999; font-size: 0.85em; margin-top: 20px; border-top: 1px solid #eee; padding-top: 15px;">Jika Anda tidak merasa meminta reset kata sandi, abaikan email ini. Kata sandi Anda tidak akan berubah.</p>
            <p style="color: #999; font-size: 0.8em; margin-top: 10px;">TATC Web App - Mohon jangan balas email ini.</p>
          </div>
        `
      });
      const timeoutPromise = new Promise((_, reject) => setTimeout(() => reject(new Error('Timeout pengiriman email (5s)')), 5000));
      await Promise.race([mailPromise, timeoutPromise]);
    } catch (emailErr) {
      console.error("Gagal mengirim email reset password:", emailErr);
    }
  }
  return ok(null, 'Jika email terdaftar, instruksi reset akan dikirim ke email tersebut.');
}

async function resetPassword(request) {
  const data = await body(request); const token = String(data.token || ''); const password = String(data.password || '');
  if (!token || password.length < 8) return fail('Token dan kata sandi minimal 8 karakter wajib diisi.', 422);
  const cols = await tableColumns('users');
  if (!cols.has('reset_token')) return fail('Fitur reset password belum dikonfigurasi pada database.', 503);
  const [rows] = await connection().query('SELECT * FROM users WHERE reset_token=? LIMIT 1', [token]);
  const user = rows[0]; if (!user) return fail('Token reset tidak valid atau sudah digunakan.', 400);
  if ('reset_token_expires_at' in user && user.reset_token_expires_at && new Date(user.reset_token_expires_at).getTime() < Date.now()) return fail('Token reset sudah kedaluwarsa.', 400);
  const hash = await bcrypt.hash(password, 12);
  const pool = connection();
  if (cols.has('reset_token_expires_at')) await pool.query('UPDATE users SET password_hash=?, reset_token=NULL, reset_token_expires_at=NULL WHERE id=?', [hash, user.id]);
  else await pool.query('UPDATE users SET password_hash=?, reset_token=NULL WHERE id=?', [hash, user.id]);
  return ok(null, 'Kata sandi berhasil diubah.');
}

async function verifyEmail(params) {
  const token = params.get('token'); if (!token) return fail('Token verifikasi tidak ditemukan.', 422);
  const cols = await tableColumns('users');
  if (!cols.has('verification_token')) return fail('Verifikasi email belum dikonfigurasi pada database.', 503);
  const [rows] = await connection().query('SELECT id FROM users WHERE verification_token=? LIMIT 1', [token]);
  if (!rows[0]) return fail('Token verifikasi tidak valid.', 400);
  const pool = connection();
  if (cols.has('email_verified_at')) await pool.query('UPDATE users SET email_verified_at=NOW(), verification_token=NULL WHERE id=?', [rows[0].id]);
  else await pool.query('UPDATE users SET verification_token=NULL WHERE id=?', [rows[0].id]);
  return ok(null, 'Email berhasil diverifikasi.');
}

async function resendVerification(request) {
  const ip = getClientIp(request);
  const rl = checkRateLimit(`resend:${ip}`, 3, 900);
  if (!rl.allowed) return fail(`Terlalu banyak permintaan kirim ulang verifikasi. Silakan tunggu ${rl.retryAfter} detik.`, 429);

  const data = await body(request);
  const email = String(data.email || '').trim().toLowerCase();
  if (!email) return fail('Email wajib diisi.', 422);

  const user = await findUserByEmail(email);
  if (!user) return ok(null, 'Jika email terdaftar, tautan verifikasi baru telah dikirim.');

  if (user.email_verified_at) return fail('Email ini sudah diverifikasi sebelumnya.', 400);

  const cols = await tableColumns('users');
  if (!cols.has('verification_token')) return fail('Verifikasi email belum dikonfigurasi pada database.', 503);

  const verifyToken = crypto.randomBytes(32).toString('hex');
  await connection().query('UPDATE users SET verification_token=? WHERE id=?', [verifyToken, user.id]);

  try {
    const transporter = nodemailer.createTransport({
      host: process.env.SMTP_HOST,
      port: Number(process.env.SMTP_PORT),
      secure: Number(process.env.SMTP_PORT),
      connectionTimeout: 5000,
      greetingTimeout: 5000,
      socketTimeout: 5000,
      auth: {
        user: process.env.SMTP_USER,
        pass: process.env.SMTP_PASS,
      },
    });

    const frontendUrl = process.env.FRONTEND_URL;
    const verifyUrl = `${frontendUrl}/verify-email?token=${verifyToken}`;

    const mailPromise = transporter.sendMail({
      from: process.env.SMTP_FROM,
      to: email,
      subject: 'Kirim Ulang: Verifikasi Email Anda - TATC',
      html: `
        <div style="font-family: sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #ddd; border-radius: 8px;">
          <h2 style="color: #dc2626;">Verifikasi Email Anda</h2>
          <p>Anda baru saja meminta pengiriman ulang tautan verifikasi. Silakan klik tombol di bawah ini untuk memverifikasi alamat email Anda agar Anda bisa masuk (login):</p>
          <div style="text-align: center; margin: 30px 0;">
            <a href="${verifyUrl}" style="background-color: #dc2626; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;">Verifikasi Email Saya</a>
          </div>
          <p style="color: #666; font-size: 0.9em;">Jika tombol tidak berfungsi, salin tautan berikut ke browser Anda: <br/> <a href="${verifyUrl}">${verifyUrl}</a></p>
          <p style="color: #999; font-size: 0.8em; margin-top: 30px;">TATC Web App - Mohon jangan balas email ini.</p>
        </div>
      `
    });
    const timeoutPromise = new Promise((_, reject) => setTimeout(() => reject(new Error('Jaringan memblokir koneksi email (Timeout 5s)')), 5000));
    await Promise.race([mailPromise, timeoutPromise]);
  } catch (emailErr) {
    console.error("Gagal mengirim ulang email verifikasi:", emailErr);
  }

  return ok(null, 'Tautan verifikasi baru telah dikirim ke email Anda.');
}
async function verifyCertificate(params) {
  const code = params.get('code'); if (!code) return fail('Kode verifikasi wajib diisi.', 422);
  const [rows] = await connection().query('SELECT * FROM certificates WHERE verification_code=? LIMIT 1', [code]);
  return rows[0] ? ok(rows[0]) : fail('Sertifikat tidak ditemukan.', 404);
}


async function importCsv(route, request) {
  const session = await requireAuth(ADMIN_ROLES);
  assertNotReadOnlyAdmin(session);
  const form = await request.formData();
  const file = form.get('file');
  if (!file || typeof file.text !== 'function') return fail('File CSV wajib dipilih.', 422);
  const text = await file.text();
  const lines = text.split(/\r?\n/).filter(Boolean);
  if (lines.length < 2) return fail('CSV tidak berisi data.', 422);
  const headers = lines.shift().split(',').map(v => v.trim().replace(/^"|"$/g, ''));
  const pool = connection();
  const target = route === 'participants/import' ? 'participants' : 'instructors';
  const allowed = new Set(target === 'participants' ? ['participant_number', 'full_name', 'email', 'phone', 'status'] : ['full_name', 'email', 'phone', 'status']);
  let imported = 0;
  for (const line of lines) {
    const values = line.split(',').map(v => v.trim().replace(/^"|"$/g, ''));
    const row = Object.fromEntries(headers.map((h, i) => [h, values[i] ?? '']));
    const clean = Object.fromEntries(Object.entries(row).filter(([k]) => allowed.has(k)));
    if (!clean.full_name) continue;
    const keys = Object.keys(clean); const vals = keys.map(k => clean[k] || null);
    await pool.query(`INSERT INTO ${target} (${keys.map(k => `\`${k}\``).join(',')}) VALUES (${keys.map(() => '?').join(',')})`, vals);
    imported++;
  }
  return ok({ imported }, `${imported} data berhasil diimpor.`);
}

async function portal(route, request, params) {
  const session = await getSession();
  if (!session) return fail('Unauthorized', 401);
  const pool = connection();
  if (route === 'portal/instructor_dashboard') {
    let instructorId;
    if (['SUPERADMIN', 'ADMIN'].includes(session.role) && params.get('instructor_id')) {
      instructorId = Number(params.get('instructor_id'));
    } else {
      if (normalizeRole(session.role) !== 'INSTRUKTUR') return fail('Akses ditolak. Khusus instruktur.', 403);
      const user = await findUserByEmail(session.email);
      const profile = user ? await profileFor(user) : null;
      if (!profile) return fail('Profil instruktur tidak ditemukan.', 404);
      instructorId = profile.id;
    }
    const [rows] = await pool.query(`SELECT s.*, b.name batch_name, m.name module_name, r.name room_name
      FROM sessions s JOIN batches b ON b.id=s.batch_id LEFT JOIN modules m ON m.id=s.module_id LEFT JOIN rooms r ON r.id=s.room_id
      JOIN session_instructors si ON si.session_id=s.id
      WHERE si.instructor_id=?
        AND s.session_date >= DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)
      ORDER BY s.session_date, s.start_time LIMIT 60`, [instructorId]).catch(() => [[]]);
    return ok({ upcoming_sessions: rows });
  }
  if (route === 'portal/student_dashboard') {
    let participantId;
    if (['SUPERADMIN', 'ADMIN'].includes(session.role) && params.get('participant_id')) {
      participantId = Number(params.get('participant_id'));
    } else {
      const user = await findUserByEmail(session.email);
      const profile = user ? await profileFor(user) : null;
      if (!profile) return fail('Profil peserta tidak ditemukan.', 404);
      participantId = profile.id;
    }
    const [batches] = await pool.query(`
      SELECT b.*, p.name program_name, p.code program_code, p.description as program_description, bp.status as enrollment_status 
      FROM batch_participants bp 
      JOIN batches b ON b.id=bp.batch_id 
      JOIN programs p ON p.id=b.program_id 
      WHERE bp.participant_id=? AND b.deleted_at IS NULL 
      ORDER BY b.start_date DESC
    `, [participantId]).catch(() => [[]]);

    const [sessions] = await pool.query(`
      SELECT s.*, b.name batch_name, b.code batch_code, p.name program_name, p.id as program_id, m.name module_name, r.name room_name,
             (SELECT GROUP_CONCAT(i.full_name SEPARATOR ', ') FROM session_instructors si JOIN instructors i ON i.id=si.instructor_id WHERE si.session_id=s.id) as instructor_name
      FROM batch_participants bp 
      JOIN batches b ON b.id=bp.batch_id 
      JOIN programs p ON p.id=b.program_id 
      JOIN sessions s ON s.batch_id=b.id 
      LEFT JOIN modules m ON m.id=s.module_id 
      LEFT JOIN rooms r ON r.id=s.room_id 
      WHERE bp.participant_id=? AND s.session_date>=CURDATE() 
      ORDER BY s.session_date ASC, s.start_time ASC LIMIT 50
    `, [participantId]).catch(() => [[]]);

    const [openPrograms] = await pool.query(`
      SELECT b.id as batch_id, b.code as batch_code, b.name as batch_name, b.start_date, b.end_date, b.registration_fee,
             p.id as program_id, p.code as program_code, p.name as program_name, p.description, p.requirements
      FROM batches b
      JOIN programs p ON p.id = b.program_id
      WHERE b.status IN ('ACTIVE', 'OPEN', 'PLANNED') AND b.deleted_at IS NULL AND p.deleted_at IS NULL
        AND b.id NOT IN (SELECT batch_id FROM batch_participants WHERE participant_id=?)
      ORDER BY b.start_date DESC, b.created_at DESC
    `, [participantId]).catch(() => [[]]);

    const [att] = await pool.query(`SELECT status, COUNT(*) total FROM attendance WHERE participant_id=? GROUP BY status`, [participantId]).catch(() => [[]]);
    const attendance_stats = Object.fromEntries(att.map(x => [x.status, Number(x.total)]));
    return ok({ batches, upcoming_sessions: sessions, open_programs: openPrograms, attendance_stats, materials: [] });
  }
  if (route === 'portal/attendance') {
    if (request.method === 'GET') {
      const sessionId = Number(params.get('session_id') || 0);
      const [rows] = await pool.query(`SELECT bp.participant_id, p.full_name, p.participant_number, COALESCE(a.status,'ABSENT') status, COALESCE(a.notes,'') notes FROM sessions s JOIN batch_participants bp ON bp.batch_id=s.batch_id JOIN participants p ON p.id=bp.participant_id LEFT JOIN attendance a ON a.session_id=s.id AND a.participant_id=p.id WHERE s.id=? ORDER BY p.full_name`, [sessionId]).catch(() => [[]]);
      return ok(rows);
    }
    if (request.method === 'POST') {
      if (!['SUPERADMIN', 'ADMIN', 'INSTRUKTUR'].includes(session.role)) {
        return fail('Hanya instruktur atau admin yang berhak mencatat presensi.', 403);
      }
      assertNotReadOnlyAdmin(session);
      const data = await body(request); const items = Array.isArray(data.attendances) ? data.attendances : [];
      const sessionId = Number(data.session_id || 0);
      for (const item of items) await pool.query(`INSERT INTO attendance(session_id,participant_id,status,notes,recorded_by) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),notes=VALUES(notes),recorded_by=VALUES(recorded_by)`, [sessionId, item.participant_id, item.status, item.notes || null, session.id]);
      return ok(null, 'Presensi berhasil disimpan.');
    }
  }
  if (route === 'portal/materials') {
    return ok([]);
  }

  // ── Portal instruktur: daftar session eligible untuk BAP ────────────────
  if (route === 'portal/instructor/bap') {
    if (normalizeRole(session.role) !== 'INSTRUKTUR') return fail('Akses ditolak.', 403);
    const user = await findUserByEmail(session.email);
    const profile = user ? await profileFor(user) : null;
    if (!profile) return fail('Profil instruktur tidak ditemukan.', 404);
    const instructorId = profile.id;

    // Sessions yang di-assign ke instruktur ini, eligible H-1 s/d H+1
    const [eligibleSessions] = await pool.query(
      `SELECT s.id, s.title, s.session_date, s.start_time, s.end_time, s.status,
              bt.name batch_name, bt.id batch_id,
              p.name program_name,
              m.name module_name, m.id module_id,
              mt.title topic_title, mt.sequence_no topic_sequence, mt.id topic_id,
              r.name room_name,
              bap.id bap_id, bap.status bap_status
       FROM session_instructors si
       JOIN sessions s ON s.id = si.session_id
       JOIN batches bt ON bt.id = s.batch_id
       JOIN programs p ON p.id = bt.program_id
       LEFT JOIN modules m ON m.id = s.module_id
       LEFT JOIN module_topics mt ON mt.id = s.topic_id
       LEFT JOIN rooms r ON r.id = s.room_id
       LEFT JOIN bap ON bap.session_id = s.id AND bap.instructor_id = ?
       WHERE si.instructor_id = ?
         AND s.session_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                                AND DATE_ADD(CURDATE(), INTERVAL 1 DAY)
       ORDER BY s.session_date DESC, s.start_time`,
      [instructorId, instructorId]
    ).catch(() => [[]]);

    // All BAP history for this instructor
    const [history] = await pool.query(
      `SELECT b.id, b.status, b.teaching_date, b.method, b.submitted_at, b.review_notes,
              s.title session_title, s.session_date,
              bt.name batch_name, p.name program_name,
              mt.title topic_title, mt.sequence_no topic_sequence
       FROM bap b
       JOIN sessions s ON s.id = b.session_id
       JOIN batches bt ON bt.id = s.batch_id
       JOIN programs p ON p.id = bt.program_id
       LEFT JOIN module_topics mt ON mt.id = b.topic_id
       WHERE b.instructor_id = ?
       ORDER BY b.teaching_date DESC LIMIT 30`,
      [instructorId]
    ).catch(() => [[]]);

    return ok({ eligible_sessions: eligibleSessions, history });
  }

  // ── Portal instruktur: GET detail BAP milik instruktur ──────────────────
  if (route.match(/^portal\/instructor\/bap\/\d+$/)) {
    if (normalizeRole(session.role) !== 'INSTRUKTUR') return fail('Akses ditolak.', 403);
    const user = await findUserByEmail(session.email);
    const profile = user ? await profileFor(user) : null;
    if (!profile) return fail('Profil instruktur tidak ditemukan.', 404);

    const bapId = Number(route.split('/')[3]);
    const [rows] = await pool.query(
      `SELECT b.*,
              i.full_name instructor_name,
              s.title session_title, s.session_date, s.start_time, s.end_time,
              bt.name batch_name, bt.id batch_id,
              p.name program_name,
              m.name module_name,
              mt.title topic_title, mt.sequence_no topic_sequence,
              r.name room_name
       FROM bap b
       JOIN instructors i ON i.id = b.instructor_id
       JOIN sessions s ON s.id = b.session_id
       JOIN batches bt ON bt.id = s.batch_id
       JOIN programs p ON p.id = bt.program_id
       LEFT JOIN modules m ON m.id = s.module_id
       LEFT JOIN module_topics mt ON mt.id = b.topic_id
       LEFT JOIN rooms r ON r.id = s.room_id
       WHERE b.id = ? AND b.instructor_id = ? LIMIT 1`,
      [bapId, profile.id]
    );
    if (!rows[0]) return fail('BAP tidak ditemukan.', 404);
    const [att] = await pool.query(
      `SELECT ba.*, p.full_name, p.participant_number
       FROM bap_attendance ba JOIN participants p ON p.id = ba.participant_id
       WHERE ba.bap_id = ? ORDER BY p.full_name`, [bapId]
    );
    return ok({ ...rows[0], attendance: att });
  }

  // ── Portal instruktur: generate form BAP dari session_id ────────────────
  if (route.match(/^portal\/instructor\/bap\/session\/\d+$/)) {
    if (normalizeRole(session.role) !== 'INSTRUKTUR') return fail('Akses ditolak.', 403);
    const user = await findUserByEmail(session.email);
    const profile = user ? await profileFor(user) : null;
    if (!profile) return fail('Profil instruktur tidak ditemukan.', 404);

    const sessionId = Number(route.split('/')[4]);
    // Validate session belongs to instructor
    const [siRows] = await pool.query(
      `SELECT si.session_id FROM session_instructors si WHERE si.session_id = ? AND si.instructor_id = ? LIMIT 1`,
      [sessionId, profile.id]
    );
    if (!siRows[0]) return fail('Anda tidak ditugaskan di sesi ini.', 403);

    // Validate date window (H-1 s/d H+1)
    const [sRows] = await pool.query(
      `SELECT s.*, bt.name batch_name, bt.id batch_id, p.name program_name,
              m.name module_name, m.id module_id,
              mt.title topic_title, mt.id topic_id, mt.sequence_no topic_sequence, mt.duration_hours,
              r.name room_name
       FROM sessions s
       JOIN batches bt ON bt.id = s.batch_id
       JOIN programs p ON p.id = bt.program_id
       LEFT JOIN modules m ON m.id = s.module_id
       LEFT JOIN module_topics mt ON mt.id = s.topic_id
       LEFT JOIN rooms r ON r.id = s.room_id
       WHERE s.id = ? LIMIT 1`, [sessionId]
    );
    if (!sRows[0]) return fail('Sesi tidak ditemukan.', 404);
    const sess = sRows[0];
    const sessionDate = new Date(sess.session_date);
    const today = new Date(); today.setHours(0,0,0,0);
    const diffDays = Math.round((sessionDate - today) / 86400000);
    if (diffDays < -1 || diffDays > 1) return fail('BAP hanya dapat dibuat di H-1, hari-H, atau H+1 kelas.', 422);

    // Check existing BAP
    const [existBap] = await pool.query(
      `SELECT b.*, ba.participant_id, ba.status attendance_status, ba.notes attendance_notes
       FROM bap b
       LEFT JOIN bap_attendance ba ON ba.bap_id = b.id
       WHERE b.session_id = ? AND b.instructor_id = ?`,
      [sessionId, profile.id]
    );
    const existingBap = existBap[0]
      ? {
          ...existBap[0],
          attendance: existBap.filter(row => row.participant_id).map(row => ({
            participant_id: row.participant_id,
            status: row.attendance_status,
            notes: row.attendance_notes,
          })),
        }
      : null;

    // Participants from batch
    const [participants] = await pool.query(
      `SELECT bp.participant_id, p.full_name, p.participant_number
       FROM batch_participants bp JOIN participants p ON p.id = bp.participant_id
       WHERE bp.batch_id = ? AND p.deleted_at IS NULL ORDER BY p.full_name`,
      [sess.batch_id]
    );

    return ok({
      session: sess,
      instructor: { id: profile.id, full_name: profile.full_name },
      participants,
      existing_bap: existingBap,
    });
  }

  if (route === 'portal/profile') {
    const role = normalizeRole(session.role);
    if (role === 'PESERTA') {
      let rows;
      try {
        [rows] = await pool.query(
          'SELECT id, participant_number, full_name, nik, birth_place, birth_date, gender, marital_status, phone, email, address, occupation, institution, status FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1',
          [session.email]
        );
      } catch {
        [rows] = await pool.query(
          'SELECT id, participant_number, full_name, birth_place, birth_date, gender, marital_status, phone, email, address, status FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1',
          [session.email]
        );
      }
      return rows[0] ? ok(rows[0]) : fail('Profil peserta tidak ditemukan.', 404);
    }
    if (role === 'INSTRUKTUR') {
      let rows;
      try {
        [rows] = await pool.query(
          'SELECT id, full_name, email, phone, status, availability_json FROM instructors WHERE email = ? AND deleted_at IS NULL LIMIT 1',
          [session.email]
        );
      } catch {
        [rows] = await pool.query(
          'SELECT id, full_name, email, phone, status FROM instructors WHERE email = ? AND deleted_at IS NULL LIMIT 1',
          [session.email]
        );
      }
      return rows[0] ? ok(rows[0]) : fail('Profil instruktur tidak ditemukan.', 404);
    }
    return fail('Endpoint ini hanya untuk peserta dan instruktur.', 403);
  }

  if (route === 'portal/certificates') {
    if (normalizeRole(session.role) !== 'PESERTA') return fail('Hanya untuk peserta.', 403);
    const [participant] = await pool.query('SELECT id FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1', [session.email]);
    if (!participant[0]) return ok([]);
    const [rows] = await pool.query(
      'SELECT * FROM certificates WHERE participant_id = ? ORDER BY issue_date DESC',
      [participant[0].id]
    );
    return ok(rows);
  }

  return fail('Portal endpoint tidak ditemukan.', 404);
}

export async function GET(request, context) {
  try {
    const { path = [] } = await context.params; const route = path.join('/'); const params = new URL(request.url).searchParams;
    if (route === 'auth/me') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      const user = await findUserByEmail(session.email);
      const subject = user || session;
      return ok({
        ...session,
        role: normalizeRole(user?.role || user?.resolved_role?.split(',')[0] || session.role),
        amto_role: resolveAmtoRole(subject),
        read_only_audit: isReadOnlyAuditSession(subject),
        profile: user ? await profileFor(user) : null,
      });
    }
    if (route === 'dashboard/stats') return await dashboard();
    if (route === 'public/open-programs') {
      const pool = connection();
      const [rows] = await pool.query(`
        SELECT b.id as batch_id, b.code as batch_code, b.name as batch_name, b.start_date, b.end_date, b.status as batch_status,
               p.id as program_id, p.code as program_code, p.name as program_name, p.description, p.requirements
        FROM batches b
        JOIN programs p ON p.id = b.program_id
        WHERE b.status IN ('ACTIVE', 'OPEN', 'PLANNED') AND b.deleted_at IS NULL AND p.deleted_at IS NULL
        ORDER BY b.start_date DESC, b.created_at DESC
      `);
      return ok(rows);
    }
    if (route === 'public/verify') return await verifyCertificate(params);
    if (route === 'auth/verify-email') return await verifyEmail(params);
    if (route.match(/^admin\/programs\/\d+\/fields$/)) {
      await requireAuth(ADMIN_ROLES);
      const programId = route.split('/')[2];
      const pool = connection();
      const [rows] = await pool.query('SELECT * FROM program_form_fields WHERE program_id=? ORDER BY order_index', [programId]).catch(() => [[]]);
      return ok(rows);
    }
    if (route.match(/^admin\/participants\/\d+$/)) {
      await requireAuth(ADMIN_ROLES);
      const participantId = Number(route.split('/')[2]);
      const pool = connection();

      // Base profile — with fallback if new columns not yet migrated
      let profileRows;
      try {
        [profileRows] = await pool.query(
          `SELECT id, participant_number, full_name, nik, birth_place, birth_date, gender,
                  marital_status, phone, email, address, occupation, institution, status,
                  created_at, updated_at
           FROM participants WHERE id = ? AND deleted_at IS NULL LIMIT 1`,
          [participantId]
        );
      } catch {
        [profileRows] = await pool.query(
          `SELECT id, participant_number, full_name, birth_place, birth_date, gender,
                  marital_status, phone, email, address, status, created_at, updated_at
           FROM participants WHERE id = ? AND deleted_at IS NULL LIMIT 1`,
          [participantId]
        );
      }
      if (!profileRows[0]) return fail('Peserta tidak ditemukan.', 404);

      // Batches enrolled
      const [batches] = await pool.query(
        `SELECT bp.status enroll_status, bp.enrolled_at,
                b.id batch_id, b.code batch_code, b.name batch_name, b.start_date, b.end_date, b.status batch_status,
                p.id program_id, p.name program_name, p.code program_code
         FROM batch_participants bp
         JOIN batches b ON b.id = bp.batch_id
         JOIN programs p ON p.id = b.program_id
         WHERE bp.participant_id = ? AND b.deleted_at IS NULL
         ORDER BY b.start_date DESC`,
        [participantId]
      ).catch(() => [[]]);

      // Attendance summary
      const [attStats] = await pool.query(
        `SELECT status, COUNT(*) total FROM attendance WHERE participant_id = ? GROUP BY status`,
        [participantId]
      ).catch(() => [[]]);
      const attendance_stats = Object.fromEntries(attStats.map(r => [r.status, Number(r.total)]));
      const totalSessions = Object.values(attendance_stats).reduce((s, v) => s + v, 0);

      // Recent attendance (last 20)
      const [attendanceRows] = await pool.query(
        `SELECT a.status, a.recorded_at, s.title session_title, s.session_date,
                b.name batch_name, m.name module_name
         FROM attendance a
         JOIN sessions s ON s.id = a.session_id
         JOIN batches b ON b.id = s.batch_id
         LEFT JOIN modules m ON m.id = s.module_id
         WHERE a.participant_id = ?
         ORDER BY s.session_date DESC LIMIT 20`,
        [participantId]
      ).catch(() => [[]]);

      // Exam results
      const [examRows] = await pool.query(
        `SELECT er.score, er.status, er.exam_date, er.notes,
                e.name exam_name, e.type exam_type
         FROM exam_results er
         JOIN exams e ON e.id = er.exam_id
         WHERE er.participant_id = ?
         ORDER BY er.exam_date DESC`,
        [participantId]
      ).catch(() => [[]]);

      // Certificates
      const [certRows] = await pool.query(
        `SELECT id, certificate_number, verification_code, issue_date, expiry_date, status
         FROM certificates WHERE participant_id = ? ORDER BY issue_date DESC`,
        [participantId]
      ).catch(() => [[]]);

      // Registrations
      const [regRows] = await pool.query(
        `SELECT pr.id, pr.status, pr.total_amount, pr.submitted_at, pr.reviewed_at, pr.notes,
                b.name batch_name, prog.name program_name
         FROM participant_registrations pr
         JOIN batches b ON b.id = pr.batch_id
         JOIN programs prog ON prog.id = b.program_id
         WHERE pr.participant_id = ? ORDER BY pr.submitted_at DESC`,
        [participantId]
      ).catch(() => [[]]);

      return ok({
        profile: profileRows[0],
        batches,
        attendance_stats,
        total_sessions: totalSessions,
        recent_attendance: attendanceRows,
        exam_results: examRows,
        certificates: certRows,
        registrations: regRows,
      });
    }

    // ── module_topics: GET list atau single ──────────────────────────────────
    
    if (route.match(/^admin\/instructors\/\d+$/)) {
      await requireAuth(ADMIN_ROLES);
      const instructorId = Number(route.split('/')[2]);
      const pool = connection();
      let profileRows = [];
      try {
        [profileRows] = await pool.query('SELECT * FROM instructors WHERE id = ? AND deleted_at IS NULL LIMIT 1', [instructorId]);
      } catch (e) {
        return fail('Gagal memuat profil instruktur.', 500);
      }
      if (!profileRows[0]) return fail('Instruktur tidak ditemukan.', 404);

      const [sessions] = await pool.query(
        `SELECT s.id, s.title, s.session_date, s.start_time, s.end_time, s.status, b.name as batch_name
         FROM sessions s
         JOIN session_instructors si ON si.session_id = s.id
         JOIN batches b ON b.id = s.batch_id
         WHERE si.instructor_id = ? AND s.deleted_at IS NULL
         ORDER BY s.session_date DESC LIMIT 20`,
        [instructorId]
      ).catch(() => [[]]);

      return ok({
        profile: profileRows[0],
        sessions
      });
    }

    if (route === 'module_topics') {
      await requireAuth(ADMIN_ROLES);
      const pool = connection();
      const moduleId = params.get('module_id');
      if (moduleId) {
        const [rows] = await pool.query(
          `SELECT mt.*, m.name module_name FROM module_topics mt JOIN modules m ON m.id = mt.module_id
           WHERE mt.module_id = ? ORDER BY mt.sequence_no ASC`,
          [moduleId]
        );
        return ok(rows);
      }
      if (id) {
        const [rows] = await pool.query(`SELECT * FROM module_topics WHERE id = ? LIMIT 1`, [id]);
        return rows[0] ? ok(rows[0]) : fail('Topik tidak ditemukan.', 404);
      }
      const [rows] = await pool.query(`SELECT mt.*, m.name module_name FROM module_topics mt JOIN modules m ON m.id = mt.module_id ORDER BY m.name, mt.sequence_no`);
      return ok(rows);
    }

    // ── BAP: GET list (admin) ────────────────────────────────────────────────
    if (route === 'bap') {
      await requireAuth(ADMIN_ROLES);
      const pool = connection();
      const id = params.get('id');
      if (id) {
        const [rows] = await pool.query(
          `SELECT b.*,
                  i.full_name instructor_name,
                  s.title session_title, s.session_date, s.start_time, s.end_time,
                  bt.name batch_name, bt.code batch_code,
                  p.name program_name,
                  m.name module_name,
                  mt.title topic_title, mt.sequence_no topic_sequence,
                  r.name room_name,
                  u.name reviewer_name
           FROM bap b
           JOIN instructors i ON i.id = b.instructor_id
           JOIN sessions s ON s.id = b.session_id
           JOIN batches bt ON bt.id = s.batch_id
           JOIN programs p ON p.id = bt.program_id
           LEFT JOIN modules m ON m.id = s.module_id
           LEFT JOIN module_topics mt ON mt.id = b.topic_id
           LEFT JOIN rooms r ON r.id = s.room_id
           LEFT JOIN users u ON u.id = b.reviewed_by
           WHERE b.id = ? LIMIT 1`, [id]
        );
        if (!rows[0]) return fail('BAP tidak ditemukan.', 404);
        // fetch bap_attendance
        const [att] = await pool.query(
          `SELECT ba.*, p.full_name, p.participant_number
           FROM bap_attendance ba JOIN participants p ON p.id = ba.participant_id
           WHERE ba.bap_id = ? ORDER BY p.full_name`, [id]
        );
        return ok({ ...rows[0], attendance: att });
      }
      // list with filters
      const statusF   = params.get('status');
      const batchF    = params.get('batch_id');
      const instrF    = params.get('instructor_id');
      const where = ['1=1'];
      const vals  = [];
      if (statusF) { where.push('b.status = ?'); vals.push(statusF); }
      if (batchF)  { where.push('s.batch_id = ?'); vals.push(batchF); }
      if (instrF)  { where.push('b.instructor_id = ?'); vals.push(instrF); }
      const [rows] = await pool.query(
        `SELECT b.id, b.status, b.teaching_date, b.method, b.submitted_at, b.sync_attendance,
                i.full_name instructor_name,
                s.title session_title, s.session_date,
                bt.name batch_name, p.name program_name,
                mt.title topic_title, mt.sequence_no topic_sequence
         FROM bap b
         JOIN instructors i ON i.id = b.instructor_id
         JOIN sessions s ON s.id = b.session_id
         JOIN batches bt ON bt.id = s.batch_id
         JOIN programs p ON p.id = bt.program_id
         LEFT JOIN module_topics mt ON mt.id = b.topic_id
         WHERE ${where.join(' AND ')}
         ORDER BY b.teaching_date DESC, b.submitted_at DESC`, vals
      );
      return ok(rows);
    }

    if (route === 'portal/amto-registration') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      const pool = connection();
      const q = (params.get('q') || '').trim();
      const [schedules] = await pool.query(
        `SELECT id, batch_code, program_name, start_date, end_date, room_location, status
           FROM moodle.mdl_amto_schedules
          WHERE LOWER(status) NOT IN ('void', 'voided')
          ORDER BY start_date ASC, id ASC`
      ).catch(() => [[]]);

      // SEC-Samuel-01 (IAM-03, DP-01, DP-02, SCP-01 & SCP-07):
      // Jangan pernah mengekspor kolom password_hash dari mdl_amto_registrations,
      // serta terapkan PII Masking (NIK, No. Telepon, Email) untuk pencarian lintas akun & view Manajemen (R08).
      const safeCols = `id, registration_no, userid, username, fullname, nik, email, phone, organization, amel_no, schedule_id, program_name, doc_ktp, doc_ijazah, doc_pendukung, status, admin_notes, created_by, verified_by, timecreated, timemodified`;
      let rawRegistrations = [];
      if (q !== '') {
        [rawRegistrations] = await pool.query(
          `SELECT ${safeCols} FROM moodle.mdl_amto_registrations
            WHERE LOWER(status) NOT IN ('void', 'voided')
              AND (LOWER(registration_no) = LOWER(?) OR LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?))
            ORDER BY timecreated DESC`,
          [q, q, q]
        ).catch(() => [[]]);
      } else if (['SUPERADMIN', 'ADMIN'].includes(session.role)) {
        [rawRegistrations] = await pool.query(
          `SELECT ${safeCols} FROM moodle.mdl_amto_registrations
            WHERE LOWER(status) NOT IN ('void', 'voided')
            ORDER BY timecreated DESC`
        ).catch(() => [[]]);
      } else {
        const uname = session.email.split('@')[0].toLowerCase();
        [rawRegistrations] = await pool.query(
          `SELECT ${safeCols} FROM moodle.mdl_amto_registrations
            WHERE LOWER(status) NOT IN ('void', 'voided')
              AND (LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?))
            ORDER BY timecreated DESC`,
          [session.email, uname]
        ).catch(() => [[]]);
      }

      const amtoRole = resolveAmtoRole(session);
      const isStaffVerifier = ['R04_TM', 'R05_CERT', 'R06_QA', 'R07_ADMIN_IT'].includes(amtoRole);
      const sessionUname = String(session.email || '').split('@')[0].toLowerCase();

      const registrations = rawRegistrations.map(reg => {
        const isOwner =
          String(reg.email || '').trim().toLowerCase() === String(session.email || '').trim().toLowerCase() ||
          String(reg.username || '').trim().toLowerCase() === sessionUname;
        const canSeeFullPii = (isOwner || isStaffVerifier) && amtoRole !== 'R08_MANAGEMENT';
        return {
          ...reg,
          nik: canSeeFullPii ? reg.nik : maskNik(reg.nik),
          phone: canSeeFullPii ? reg.phone : maskPhone(reg.phone),
          email: (isOwner || isStaffVerifier) ? reg.email : maskEmail(reg.email),
          doc_ktp: (isOwner || isStaffVerifier) ? reg.doc_ktp : '',
          doc_ijazah: (isOwner || isStaffVerifier) ? reg.doc_ijazah : '',
          doc_pendukung: (isOwner || isStaffVerifier) ? reg.doc_pendukung : '',
        };
      });

      const [moodleUsers] = await pool.query(
        `SELECT id, username, firstname, lastname, email
           FROM moodle.mdl_user
          WHERE LOWER(email) = LOWER(?) AND deleted = 0 AND suspended = 0
          LIMIT 1`,
        [session.email]
      ).catch(() => [[]]);
      const lms_account = moodleUsers[0] || null;

      return ok({ schedules, registrations, lms_account });
    }

    if (route === 'admin/registrations') {
      await requireAuth(ADMIN_ROLES);
      const pool = connection();
      const [rows] = await pool.query(`SELECT pr.*, p.full_name, p.participant_number, p.phone, p.email, b.name as batch_name, prog.name as program_name
        FROM participant_registrations pr
        JOIN participants p ON p.id = pr.participant_id
        JOIN batches b ON b.id = pr.batch_id
        JOIN programs prog ON prog.id = b.program_id
        ORDER BY pr.submitted_at DESC`).catch(() => [[]]);
      const [moodleRows] = await pool.query(`
        SELECT id, registration_no, fullname AS full_name, email, phone, organization, amel_no, program_name, status, admin_notes AS notes, timecreated
          FROM moodle.mdl_amto_registrations
         WHERE LOWER(status) NOT IN ('void', 'voided')
         ORDER BY timecreated DESC
      `).catch(() => [[]]);
      const mappedMoodle = moodleRows.map(mr => ({
        id: `moodle_${mr.id}`,
        moodle_id: mr.id,
        full_name: mr.full_name,
        participant_number: mr.registration_no,
        phone: mr.phone,
        email: mr.email,
        program_name: mr.program_name,
        batch_name: mr.organization ? `${mr.organization} (${mr.registration_no})` : mr.registration_no,
        total_amount: 0,
        status: mr.status === 'approved' ? 'ACCEPTED' : (mr.status === 'rejected' ? 'REJECTED' : 'UNDER_REVIEW'),
        submitted_at: new Date(Number(mr.timecreated || Math.floor(Date.now() / 1000)) * 1000).toISOString(),
        notes: mr.notes
      }));
      return ok([...mappedMoodle, ...rows]);
    }
    if (route.match(/^portal\/programs\/\d+\/form$/)) {
      const programId = route.split('/')[2];
      const pool = connection();
      const [rows] = await pool.query('SELECT * FROM program_form_fields WHERE program_id=? ORDER BY order_index', [programId]).catch(() => [[]]);
      return ok(rows);
    }
    if (route === 'portal/registrations') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      const user = await findUserByEmail(session.email);
      let profile = user ? await profileFor(user) : null;
      if (!profile && user) {
        const participantNumber = `P${Date.now().toString().slice(-6)}${Math.floor(Math.random() * 1000)}`;
        const [r] = await connection().query('INSERT INTO participants (participant_number, full_name, email, status) VALUES (?, ?, ?, ?)', [participantNumber, user.name || user.email.split('@')[0], user.email, 'ACTIVE']);
        profile = { id: r.insertId, participant_number: participantNumber, full_name: user.name || user.email.split('@')[0], email: user.email, status: 'ACTIVE' };
      }
      if (!profile) return fail('Participant profile not found', 404);
      const pool = connection();
      const [rows] = await pool.query(`SELECT pr.*, b.name as batch_name, b.code as batch_code, prog.name as program_name, prog.id as program_id 
        FROM participant_registrations pr 
        JOIN batches b ON b.id = pr.batch_id 
        JOIN programs prog ON prog.id = b.program_id 
        WHERE pr.participant_id=? ORDER BY pr.submitted_at DESC`, [profile.id]).catch(() => [[]]);
      return ok(rows);
    }

    if (route.startsWith('portal/')) return await portal(route, request, params);
    return await generic(route, request, params);
  } catch (e) { return fail(e.message || 'Server error.', e.status || 500); }
}

export async function POST(request, context) {
  try {
    const { path = [] } = await context.params; const route = path.join('/');
    if (route === 'auth/login') return await login(request);
    if (route === 'auth/logout') { await clearSession(); return ok(null, 'Logout berhasil.'); }
    if (route === 'register') return await register(request);
    if (route === 'auth/resend-verification') return await resendVerification(request);
    if (route === 'auth/forgot-password') return await forgotPassword(request);
    if (route === 'auth/reset-password') return await resetPassword(request);
    if (route === 'participants/import' || route === 'instructors/import') return await importCsv(route, request);
    if (route === 'auth/me') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      const user = await findUserByEmail(session.email);
      const subject = user || session;
      return ok({
        ...session,
        role: normalizeRole(user?.role || user?.resolved_role?.split(',')[0] || session.role),
        amto_role: resolveAmtoRole(subject),
        read_only_audit: isReadOnlyAuditSession(subject),
        profile: user ? await profileFor(user) : null,
      });
    }
    if (route.match(/^admin\/programs\/\d+\/fields$/)) {
      const adminSession = await requireAuth(ADMIN_ROLES);
      assertNotReadOnlyAdmin(adminSession);
      const programId = route.split('/')[2];
      const data = await body(request);
      const pool = connection();
      await pool.query('DELETE FROM program_form_fields WHERE program_id=?', [programId]);
      if (Array.isArray(data.fields)) {
        for (let i = 0; i < data.fields.length; i++) {
          const f = data.fields[i];
          await pool.query('INSERT INTO program_form_fields (program_id, label, field_type, options_json, is_required, allowed_extensions, order_index) VALUES (?,?,?,?,?,?,?)',
            [programId, f.label, f.field_type, f.options_json || null, f.is_required ? 1 : 0, f.allowed_extensions || null, i]);
        }
      }
      return ok(null, 'Form fields saved.');
    }
    if (route === 'portal/registrations') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      const user = await findUserByEmail(session.email);
      let profile = user ? await profileFor(user) : null;
      if (!profile && user) {
        const participantNumber = `P${Date.now().toString().slice(-6)}${Math.floor(Math.random() * 1000)}`;
        const [r] = await connection().query('INSERT INTO participants (participant_number, full_name, email, status) VALUES (?, ?, ?, ?)', [participantNumber, user.name || user.email.split('@')[0], user.email, 'ACTIVE']);
        profile = { id: r.insertId, participant_number: participantNumber, full_name: user.name || user.email.split('@')[0], email: user.email, status: 'ACTIVE' };
      }
      if (!profile) return fail('Participant profile not found', 404);
      const data = await body(request);
      const batchId = data.batch_id;
      const pool = connection();
      const [batchRows] = await pool.query('SELECT b.*, p.id as prog_id FROM batches b JOIN programs p ON p.id=b.program_id WHERE b.id=?', [batchId]);
      if (!batchRows[0]) return fail('Batch not found', 404);
      const batch = batchRows[0];
      const fee = Number(batch.registration_fee) || 0;
      // Convert to MySQL compatible datetime (UTC)
      const d = new Date(Date.now() + 24 * 60 * 60 * 1000);
      const deadline = d.toISOString().slice(0, 19).replace('T', ' ');
      const [res] = await pool.query(`INSERT INTO participant_registrations (participant_id, batch_id, status, total_amount, payment_deadline) VALUES (?,?,?,?,?)`,
        [profile.id, batch.id, fee > 0 ? 'PENDING_PAYMENT' : 'UNDER_REVIEW', fee, deadline]);
      const regId = res.insertId;
      for (const key of Object.keys(data)) {
        if (key.startsWith('field_')) {
          const fieldId = key.split('_')[1];
          const val = data[key];
          if (val && typeof val.arrayBuffer === 'function') {
            const url = await saveFile(val, 'documents');
            await pool.query('INSERT INTO participant_form_answers (registration_id, field_id, file_url) VALUES (?,?,?)', [regId, fieldId, url]);
          } else {
            await pool.query('INSERT INTO participant_form_answers (registration_id, field_id, answer_text) VALUES (?,?,?)', [regId, fieldId, val]);
          }
        }
      }
      return ok({ id: regId }, 'Registration submitted successfully.');
    }
    if (route.match(/^portal\/registrations\/\d+\/payment$/)) {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      assertNotReadOnlyAdmin(session);
      const regId = route.split('/')[2];
      const user = await findUserByEmail(session.email);
      const profile = user ? await profileFor(user) : null;
      if (!profile && !['SUPERADMIN', 'ADMIN'].includes(session.role)) return fail('Profil peserta tidak ditemukan.', 404);
      const pool = connection();
      const [regRows] = await pool.query('SELECT * FROM participant_registrations WHERE id=?', [regId]);
      if (!regRows[0]) return fail('Pendaftaran tidak ditemukan.', 404);
      if (!['SUPERADMIN', 'ADMIN'].includes(session.role) && regRows[0].participant_id !== profile.id) {
        return fail('Akses ditolak: Anda bukan pemilik pendaftaran ini.', 403);
      }
      const data = await body(request);
      if (!data.payment_proof || typeof data.payment_proof.arrayBuffer !== 'function') return fail('Payment proof required', 400);
      const url = await saveFile(data.payment_proof, 'payments');
      await pool.query('UPDATE participant_registrations SET status=?, payment_proof_url=? WHERE id=?', ['UNDER_REVIEW', url, regId]);
      return ok(null, 'Payment proof uploaded.');
    }
    if (route === 'portal/amto-registration') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      // SEC-Hardening (SCP-06 / SCP-07): Cegah role Read-Only Audit (QA / Manajemen) melakukan mutasi pendaftaran
      assertNotReadOnlyAdmin(session);
      const data = await body(request);
      const isStaffAdmin = ['SUPERADMIN', 'ADMIN'].includes(session.role);
      const sessionEmail = String(session.email || '').trim().toLowerCase();
      const requestedEmail = String(data.email || sessionEmail).trim().toLowerCase();

      // SEC-Hardening (SCP-01 / IAM-03): Peserta non-admin hanya boleh mendaftar atas email akun miliknya sendiri
      if (!isStaffAdmin && sessionEmail && requestedEmail !== sessionEmail) {
        return fail('Akses ditolak (SCP-01): Email pendaftaran harus sesuai dengan email akun yang sedang login.', 403);
      }

      const fullname = String(data.fullname || '').trim();
      const username = String(data.username || '').trim().toLowerCase().replace(/[^a-z0-9_.-]/g, '');
      const nik = String(data.nik || '').trim();
      const email = isStaffAdmin ? requestedEmail : (sessionEmail || requestedEmail);
      const phone = String(data.phone || '').trim();
      const organization = String(data.organization || 'Mandiri / Umum').trim();
      const amel_no = String(data.amel_no || '').trim();
      const rawPassword = String(data.password || '');
      const scheduleId = Number(data.schedule_id || 0);

      if (!fullname || !username || !nik || !email || !phone) {
        return fail('Mohon lengkapi seluruh kolom wajib (Nama Lengkap, Username, NIK, Email, dan No. Telepon).', 422);
      }
      if (username === 'admin' || username === 'guest') {
        return fail('Username tersebut sudah digunakan oleh sistem. Silakan gunakan username peserta lain.', 422);
      }
      if (scheduleId <= 0) {
        return fail('Pilih program / batch pelatihan yang dituju. Setiap program dicek terpisah.', 422);
      }

      const pool = connection();
      const [sRows] = await pool.query('SELECT id, batch_code, program_name, status FROM moodle.mdl_amto_schedules WHERE id = ? LIMIT 1', [scheduleId]).catch(() => [[]]);
      if (!sRows[0] || ['void', 'voided'].includes(String(sRows[0].status || '').toLowerCase())) {
        return fail('Program / batch yang dipilih tidak ditemukan.', 404);
      }
      const progName = `${sRows[0].batch_code} – ${sRows[0].program_name}`;

      // SEC-Hardening (SCP-01 / IAM-03): Cegah klaim/pembajakan username milik akun Moodle atau pendaftar lain
      const [ownerUserRows] = await pool.query(
        `SELECT id, email FROM moodle.mdl_user
          WHERE deleted = 0 AND LOWER(username) = LOWER(?)
          LIMIT 1`,
        [username]
      ).catch(() => [[]]);
      if (ownerUserRows[0] && String(ownerUserRows[0].email || '').trim().toLowerCase() !== email) {
        return fail('Username tersebut sudah terdaftar atas email akun lain (SCP-01). Gunakan username milik Anda sendiri.', 409);
      }
      const [ownerRegRows] = await pool.query(
        `SELECT id, email FROM moodle.mdl_amto_registrations
          WHERE LOWER(status) NOT IN ('void', 'voided')
            AND LOWER(username) = LOWER(?)
            AND LOWER(email) <> LOWER(?)
          LIMIT 1`,
        [username, email]
      ).catch(() => [[]]);
      if (ownerRegRows[0]) {
        return fail('Username tersebut sudah digunakan oleh pendaftar lain (SCP-01). Gunakan username yang berbeda.', 409);
      }

      const [lastRows] = await pool.query('SELECT id FROM moodle.mdl_amto_registrations ORDER BY id DESC LIMIT 1').catch(() => [[]]);
      const nextNum = (lastRows[0]?.id ? Number(lastRows[0].id) : 0) + 1;
      const regNo = `REG-AMTO-2026-${String(nextNum).padStart(4, '0')}`;

      const docKtp = (data.doc_ktp && typeof data.doc_ktp.arrayBuffer === 'function') ? await saveFile(data.doc_ktp, 'documents') : '';
      const docIjazah = (data.doc_ijazah && typeof data.doc_ijazah.arrayBuffer === 'function') ? await saveFile(data.doc_ijazah, 'documents') : '';
      const docPendukung = (data.doc_pendukung && typeof data.doc_pendukung.arrayBuffer === 'function') ? await saveFile(data.doc_pendukung, 'documents') : '';

      const nowSec = Math.floor(Date.now() / 1000);
      // SEC-Hardening (SCP-01 / IAM-03): Cocokkan status approved & password_hash hanya berdasarkan email pemilik akun sendiri
      const [approvedRows] = await pool.query(
        `SELECT id, password_hash FROM moodle.mdl_amto_registrations
          WHERE status = 'approved'
            AND LOWER(email) = LOWER(?)
          ORDER BY id ASC LIMIT 1`,
        [email]
      ).catch(() => [[]]);
      if (rawPassword.length < 8 && !approvedRows[0]) {
        return fail('Kata sandi wajib minimal 8 karakter sesuai kebijakan keamanan IAM-03.', 422);
      }
      const passHash = rawPassword.length >= 8
        ? (await bcrypt.hash(rawPassword, 10)).replace(/^\$2[ab]\$/, '$2y$')
        : String(approvedRows[0]?.password_hash || '');

      // SEC-Hardening (SCP-01): Cegah tabrakan/penimpaan pendaftaran milik email lain lewat NIK yang sama pada batch yang sama
      if (nik !== '') {
        const [nikConflictRows] = await pool.query(
          `SELECT id FROM moodle.mdl_amto_registrations
            WHERE LOWER(status) NOT IN ('void', 'voided')
              AND schedule_id = ?
              AND nik = ?
              AND LOWER(email) <> LOWER(?)
            LIMIT 1`,
          [scheduleId, nik, email]
        ).catch(() => [[]]);
        if (nikConflictRows[0]) {
          return fail('NIK tersebut sudah terdaftar pada program ini menggunakan akun email lain.', 409);
        }
      }

      // One person may register for several programs. Match only the same program & same owner email.
      const [existingPersonRows] = await pool.query(
        `SELECT * FROM moodle.mdl_amto_registrations
          WHERE LOWER(status) NOT IN ('void', 'voided')
            AND schedule_id = ?
            AND LOWER(email) = LOWER(?)
          ORDER BY id ASC LIMIT 1`,
        [scheduleId, email]
      ).catch(() => [[]]);

      let finalId = 0;
      let finalRegNo = regNo;
      if (existingPersonRows[0] && String(existingPersonRows[0].status || '').toLowerCase() === 'approved') {
        return fail('Anda sudah disetujui untuk program ini. Untuk program lain, ajukan pendaftaran baru.', 409);
      }
      if (existingPersonRows[0]) {
        const ex = existingPersonRows[0];
        finalId = ex.id;
        finalRegNo = ex.registration_no;
        await pool.query(
          `UPDATE moodle.mdl_amto_registrations
              SET username=?, fullname=?, nik=?, email=?, phone=?, organization=?, amel_no=?,
                  schedule_id=?,
                  program_name=?,
                  password_hash=CASE WHEN ?<>'' THEN ? ELSE password_hash END,
                  doc_ktp=CASE WHEN ?<>'' THEN ? ELSE doc_ktp END,
                  doc_ijazah=CASE WHEN ?<>'' THEN ? ELSE doc_ijazah END,
                  doc_pendukung=CASE WHEN ?<>'' THEN ? ELSE doc_pendukung END,
                  status='pending',
                  admin_notes='Berkas pengajuan ulang (revisi) menunggu verifikasi Admin / Training Manager.',
                  timemodified=?
            WHERE id=?`,
          [
            username, fullname, nik, email, phone, organization, amel_no,
            scheduleId,
            progName,
            passHash, passHash,
            docKtp, docKtp,
            docIjazah, docIjazah,
            docPendukung, docPendukung,
            nowSec, finalId
          ]
        );
      } else {
        const [ins] = await pool.query(
          `INSERT INTO moodle.mdl_amto_registrations
            (registration_no, userid, username, fullname, nik, email, phone, organization, amel_no, schedule_id, program_name, password_hash, doc_ktp, doc_ijazah, doc_pendukung, status, admin_notes, created_by, verified_by, timecreated, timemodified)
           VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'Menunggu verifikasi berkas prasyarat oleh Admin / Training Manager.', 0, 0, ?, ?)`,
          [regNo, username, fullname, nik, email, phone, organization, amel_no, scheduleId, progName, passHash, docKtp, docIjazah, docPendukung, nowSec, nowSec]
        );
        finalId = ins.insertId;
      }

      await pool.query(
        `INSERT INTO participants (participant_number, full_name, phone, email, status, nik, institution, created_at, updated_at)
         VALUES (?, ?, ?, ?, 'ACTIVE', ?, ?, NOW(), NOW())
         ON DUPLICATE KEY UPDATE full_name=VALUES(full_name), phone=VALUES(phone), nik=VALUES(nik), institution=VALUES(institution), updated_at=NOW()`,
        [finalRegNo, fullname, phone, email, nik.slice(0, 20), organization]
      ).catch(() => {});

      return ok({ id: finalId, registration_no: finalRegNo }, 'Berkas registrasi & verifikasi kelayakan berhasil dikirim.');
    }

    if (route.match(/^admin\/registrations\/[^/]+\/verify$/)) {
      const session = await requireAuth(ADMIN_ROLES);
      assertNotReadOnlyAdmin(session);
      const rawId = route.split('/')[2];
      const data = await body(request);
      const status = data.status;
      const notes = data.notes || null;
      const pool = connection();

      if (String(rawId).startsWith('moodle_')) {
        const moodleId = Number(String(rawId).replace('moodle_', ''));
        const mStatus = (status === 'ACCEPTED') ? 'approved' : 'rejected';
        const mNotes = notes || (status === 'ACCEPTED' ? 'Berkas lengkap & terverifikasi (Eligible). Akun LMS telah diaktifkan.' : 'Berkas prasyarat belum sesuai / perlu revisi.');
        const nowSec = Math.floor(Date.now() / 1000);

        let targetUserId = 0;
        if (mStatus === 'approved') {
          const [regRows] = await pool.query('SELECT * FROM moodle.mdl_amto_registrations WHERE id=? LIMIT 1', [moodleId]).catch(() => [[]]);
          const reg = regRows[0];
          if (reg) {
            const parts = String(reg.fullname || '').trim().split(/\s+/);
            const firstname = parts[0] || reg.fullname || 'Peserta';
            const lastname = parts.slice(1).join(' ') || 'AMTO';
            const [existUsers] = await pool.query(
              'SELECT id FROM moodle.mdl_user WHERE (LOWER(username)=LOWER(?) OR LOWER(email)=LOWER(?)) AND deleted=0 LIMIT 1',
              [reg.username, reg.email]
            ).catch(() => [[]]);
            if (existUsers[0]) {
              targetUserId = existUsers[0].id;
              if (String(reg.password_hash || '').trim() !== '') {
                await pool.query(
                  'UPDATE moodle.mdl_user SET confirmed=1, suspended=0, firstname=?, lastname=?, email=?, password=?, timemodified=? WHERE id=?',
                  [firstname, lastname, reg.email, reg.password_hash, nowSec, targetUserId]
                ).catch(() => {});
              } else {
                await pool.query(
                  'UPDATE moodle.mdl_user SET confirmed=1, suspended=0, firstname=?, lastname=?, email=?, timemodified=? WHERE id=?',
                  [firstname, lastname, reg.email, nowSec, targetUserId]
                ).catch(() => {});
              }
            } else {
              const [insU] = await pool.query(
                `INSERT INTO moodle.mdl_user
                  (auth, confirmed, policyagreed, deleted, suspended, mnethostid, username, password, idnumber, firstname, lastname, email, phone1, institution, city, country, lang, timecreated, timemodified)
                 VALUES ('manual', 1, 1, 0, 0, 1, ?, ?, ?, ?, ?, ?, ?, ?, 'Bandung', 'ID', 'en', ?, ?)`,
                [reg.username, reg.password_hash, reg.registration_no, firstname, lastname, reg.email, reg.phone || '', reg.organization || '', nowSec, nowSec]
              ).catch(() => [{ insertId: 0 }]);
              targetUserId = insU.insertId || 0;
            }
            if (targetUserId > 0) {
              const [roles] = await pool.query("SELECT id FROM moodle.mdl_role WHERE shortname IN ('student', 'r01_trainee')").catch(() => [[]]);
              for (const r of roles) {
                const [existRa] = await pool.query('SELECT id FROM moodle.mdl_role_assignments WHERE roleid=? AND contextid=1 AND userid=? LIMIT 1', [r.id, targetUserId]).catch(() => [[]]);
                if (!existRa[0]) {
                  await pool.query(
                    'INSERT INTO moodle.mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, ?, 2)',
                    [r.id, targetUserId, nowSec]
                  ).catch(() => {});
                }
              }
            }
          }
        }

        await pool.query(
          'UPDATE moodle.mdl_amto_registrations SET userid=CASE WHEN ?>0 THEN ? ELSE userid END, status=?, admin_notes=?, timemodified=? WHERE id=?',
          [targetUserId, targetUserId, mStatus, mNotes, nowSec, moodleId]
        );
        return ok(null, 'Status verifikasi kelayakan peserta berhasil diperbarui.');
      }

      const regId = rawId;
      const [regRows] = await pool.query('SELECT * FROM participant_registrations WHERE id=?', [regId]);
      if (!regRows[0]) return fail('Registration not found', 404);
      const reg = regRows[0];
      await pool.query('UPDATE participant_registrations SET status=?, notes=?, reviewed_at=NOW(), reviewed_by=? WHERE id=?', [status, notes, session.id, regId]);
      if (status === 'ACCEPTED') {
        await pool.query('INSERT IGNORE INTO batch_participants (batch_id, participant_id, status) VALUES (?,?,?)', [reg.batch_id, reg.participant_id, 'ENROLLED']);
      }
      return ok(null, 'Registration verified.');
    }

    if (route === 'portal/profile') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      const pool = connection();
      const role = normalizeRole(session.role);
      if (role === 'PESERTA') {
        // Try with new columns first, fallback to base columns if migration not yet run
        let rows;
        try {
          [rows] = await pool.query(
            'SELECT id, participant_number, full_name, nik, birth_place, birth_date, gender, marital_status, phone, email, address, occupation, institution, status FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1',
            [session.email]
          );
        } catch {
          [rows] = await pool.query(
            'SELECT id, participant_number, full_name, birth_place, birth_date, gender, marital_status, phone, email, address, status FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1',
            [session.email]
          );
        }
        return rows[0] ? ok(rows[0]) : fail('Profil peserta tidak ditemukan.', 404);
      }
      if (role === 'INSTRUKTUR') {
        const [rows] = await pool.query(
          'SELECT id, full_name, email, phone, status FROM instructors WHERE email = ? AND deleted_at IS NULL LIMIT 1',
          [session.email]
        );
        return rows[0] ? ok(rows[0]) : fail('Profil instruktur tidak ditemukan.', 404);
      }
      return fail('Endpoint ini hanya untuk peserta dan instruktur.', 403);
    }

    if (route === 'portal/certificates') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      if (normalizeRole(session.role) !== 'PESERTA') return fail('Hanya untuk peserta.', 403);
      const pool = connection();
      const [participant] = await pool.query('SELECT id FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1', [session.email]);
      if (!participant[0]) return ok([]);
      const [rows] = await pool.query(
        'SELECT * FROM certificates WHERE participant_id = ? ORDER BY issue_date DESC',
        [participant[0].id]
      );
      return ok(rows);
    }

    // ── module_topics POST (admin) ───────────────────────────────────────────
    if (route === 'module_topics') {
      const adminSession = await requireAuth(ADMIN_ROLES);
      assertNotReadOnlyAdmin(adminSession);
      const pool = connection();
      const data = await body(request);
      const { module_id, title, description, sequence_no, duration_hours } = data;
      if (!module_id || !title) return fail('module_id dan title wajib diisi.', 422);
      const [r] = await pool.query(
        `INSERT INTO module_topics (module_id, title, description, sequence_no, duration_hours) VALUES (?,?,?,?,?)`,
        [module_id, title, description || null, sequence_no || 1, duration_hours || 2.0]
      );
      return ok({ id: r.insertId }, 'Topik berhasil dibuat.');
    }

    // ── BAP POST (instruktur — buat / update draft + submit) ────────────────
    if (route === 'portal/instructor/bap') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      if (normalizeRole(session.role) !== 'INSTRUKTUR') return fail('Akses ditolak.', 403);
      const user = await findUserByEmail(session.email);
      const profile = user ? await profileFor(user) : null;
      if (!profile) return fail('Profil instruktur tidak ditemukan.', 404);

      const pool = connection();
      const data = await body(request);
      const { session_id, method, duration_hours, location, notes, attendance, action } = data;
      // action: 'save_draft' | 'submit'

      if (!session_id) return fail('session_id wajib diisi.', 422);

      // Validate assignment
      const [siRows] = await pool.query(
        `SELECT session_id FROM session_instructors WHERE session_id = ? AND instructor_id = ? LIMIT 1`,
        [session_id, profile.id]
      );
      if (!siRows[0]) return fail('Anda tidak ditugaskan di sesi ini.', 403);

      // Validate date window
      const [sRows] = await pool.query(`SELECT session_date, topic_id FROM sessions WHERE id = ? LIMIT 1`, [session_id]);
      if (!sRows[0]) return fail('Sesi tidak ditemukan.', 404);
      const sessionDate = new Date(sRows[0].session_date);
      const today = new Date(); today.setHours(0,0,0,0);
      const diffDays = Math.round((sessionDate - today) / 86400000);
      if (diffDays < -1 || diffDays > 1) return fail('BAP hanya dapat dibuat di H-1, hari-H, atau H+1 kelas.', 422);

      const topicId = sRows[0].topic_id || null;
      const teachingDate = sessionDate.toISOString().split('T')[0];
      const newStatus = action === 'submit' ? 'SUBMITTED' : 'DRAFT';
      const submittedAt = action === 'submit' ? new Date().toISOString().slice(0,19).replace('T',' ') : null;

      // Upsert BAP
      const [existing] = await pool.query(`SELECT id, status FROM bap WHERE session_id = ? AND instructor_id = ? LIMIT 1`, [session_id, profile.id]);
      let bapId;
      if (existing[0]) {
        if (existing[0].status === 'SUBMITTED' || existing[0].status === 'APPROVED' || existing[0].status === 'REJECTED') return fail('BAP ini sudah diproses dan tidak dapat diubah.', 422);
        bapId = existing[0].id;
        await pool.query(
          `UPDATE bap SET topic_id=?, teaching_date=?, method=?, duration_hours=?, location=?, notes=?, status=?, submitted_at=COALESCE(?,submitted_at), reviewed_by=CASE WHEN ? = 'SUBMITTED' THEN NULL ELSE reviewed_by END, reviewed_at=CASE WHEN ? = 'SUBMITTED' THEN NULL ELSE reviewed_at END, review_notes=CASE WHEN ? = 'SUBMITTED' THEN NULL ELSE review_notes END, updated_at=NOW() WHERE id=?`,
          [topicId, teachingDate, method||'ONSITE', duration_hours||2.0, location||null, notes||null, newStatus, submittedAt, newStatus, newStatus, newStatus, bapId]
        );
      } else {
        const [r] = await pool.query(
          `INSERT INTO bap (session_id, instructor_id, topic_id, teaching_date, method, duration_hours, location, notes, status, submitted_at) VALUES (?,?,?,?,?,?,?,?,?,?)`,
          [session_id, profile.id, topicId, teachingDate, method||'ONSITE', duration_hours||2.0, location||null, notes||null, newStatus, submittedAt]
        );
        bapId = r.insertId;
      }

      // Upsert attendance
      if (Array.isArray(attendance)) {
        for (const a of attendance) {
          await pool.query(
            `INSERT INTO bap_attendance (bap_id, participant_id, status, notes) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE status=VALUES(status), notes=VALUES(notes)`,
            [bapId, a.participant_id, a.status || 'PRESENT', a.notes || null]
          );
        }
      }

      return ok({ id: bapId }, action === 'submit' ? 'BAP berhasil disubmit.' : 'Draft BAP tersimpan.');
    }

    return await generic(route, request, new URL(request.url).searchParams);
  } catch (e) { return fail(e.message || 'Server error.', e.status || 500); }
}

export async function PUT(request, context) {
  try {
    const { path = [] } = await context.params;
    const route = path.join('/');
    const params = new URL(request.url).searchParams;

    // ── module_topics PUT (admin) ────────────────────────────────────────────
    if (route === 'module_topics') {
      const adminSession = await requireAuth(ADMIN_ROLES);
      assertNotReadOnlyAdmin(adminSession);
      const pool = connection();
      const data = await body(request);
      const targetId = params.get('id') || data.id;
      if (!targetId) return fail('ID wajib diisi.', 422);
      const allowed = { title: data.title, description: data.description, sequence_no: data.sequence_no, duration_hours: data.duration_hours };
      const clean = Object.fromEntries(Object.entries(allowed).filter(([,v]) => v !== undefined));
      if (!Object.keys(clean).length) return fail('Tidak ada field yang diperbarui.', 422);
      const keys = Object.keys(clean);
      await pool.query(`UPDATE module_topics SET ${keys.map(k=>`\`${k}\`=?`).join(',')} WHERE id=?`, [...keys.map(k=>clean[k]), targetId]);
      return ok({ id: targetId }, 'Topik berhasil diperbarui.');
    }

    // ── BAP PUT — admin approve, reject, or request revision ────────────────
    if (route.match(/^bap\/\d+$/)) {
      const adminSession = await requireAuth(ADMIN_ROLES);
      assertNotReadOnlyAdmin(adminSession);
      const bapId = Number(route.split('/')[1]);
      const pool = connection();
      const data = await body(request);
      const { action, review_notes, sync_attendance } = data;

      const [bapRows] = await pool.query(`SELECT * FROM bap WHERE id = ? LIMIT 1`, [bapId]);
      if (!bapRows[0]) return fail('BAP tidak ditemukan.', 404);
      const bap = bapRows[0];

      if (action === 'approve' || action === 'reject' || action === 'request_revision') {
        if (bap.status !== 'SUBMITTED') return fail('Hanya BAP yang menunggu review yang dapat diproses.', 422);
        if ((action === 'reject' || action === 'request_revision') && !String(review_notes || '').trim()) {
          return fail('Catatan Admin wajib diisi untuk penolakan atau permintaan revisi.', 422);
        }
        const newStatus = action === 'approve'
          ? 'APPROVED'
          : action === 'reject'
            ? 'REJECTED'
            : 'REVISION_REQUESTED';
        await pool.query(
          `UPDATE bap SET status=?, reviewed_by=?, reviewed_at=NOW(), review_notes=? WHERE id=?`,
          [newStatus, adminSession.id, review_notes || null, bapId]
        );

        // If approved + sync requested → write to attendance table
        if (action === 'approve' && sync_attendance) {
          const [attRows] = await pool.query(`SELECT * FROM bap_attendance WHERE bap_id = ?`, [bapId]);
          for (const a of attRows) {
            await pool.query(
              `INSERT INTO attendance (session_id, participant_id, status, notes, recorded_by, recorded_at)
               VALUES (?,?,?,?,?,NOW())
               ON DUPLICATE KEY UPDATE status=VALUES(status), notes=VALUES(notes), recorded_by=VALUES(recorded_by), recorded_at=NOW()`,
              [bap.session_id, a.participant_id, a.status, a.notes || null, adminSession.id]
            );
          }
          await pool.query(`UPDATE bap SET sync_attendance=1 WHERE id=?`, [bapId]);
        }
        return ok(null, action === 'approve'
          ? 'BAP disetujui.'
          : action === 'reject'
            ? 'BAP ditolak.'
            : 'BAP dikembalikan ke instruktur untuk direvisi.');
      }
      return fail('Action tidak dikenali.', 422);
    }

    if (route === 'portal/profile') {
      const session = await getSession();
      if (!session) return fail('Unauthorized', 401);
      const pool = connection();
      const role = normalizeRole(session.role);
      const data = await body(request);

      if (role === 'PESERTA') {
        // Only allow updating safe personal-info fields — not status, email, or participant_number
        const allowed = new Set(['full_name', 'nik', 'birth_place', 'birth_date', 'gender', 'marital_status', 'phone', 'address', 'occupation', 'institution']);
        const clean = {};
        for (const [k, v] of Object.entries(data)) {
          if (allowed.has(k)) clean[k] = v === '' ? null : v;
        }
        // If new columns don't exist yet, silently drop them to avoid MySQL error
        const cols = await tableColumns('participants');
        const safeClean = Object.fromEntries(Object.entries(clean).filter(([k]) => cols.has(k)));
        if (!Object.keys(safeClean).length) return fail('Tidak ada field yang dapat diperbarui.', 422);
        const [existing] = await pool.query('SELECT id FROM participants WHERE email = ? AND deleted_at IS NULL LIMIT 1', [session.email]);
        if (!existing[0]) return fail('Profil peserta tidak ditemukan.', 404);
        const keys = Object.keys(safeClean);
        await pool.query(
          `UPDATE participants SET ${keys.map(k => `\`${k}\`=?`).join(', ')} WHERE id=?`,
          [...keys.map(k => safeClean[k]), existing[0].id]
        );
        // Refresh and return updated profile — fallback if new cols not yet migrated
        let updated;
        try {
          [updated] = await pool.query(
            'SELECT id, participant_number, full_name, nik, birth_place, birth_date, gender, marital_status, phone, email, address, occupation, institution, status FROM participants WHERE id=? LIMIT 1',
            [existing[0].id]
          );
        } catch {
          [updated] = await pool.query(
            'SELECT id, participant_number, full_name, birth_place, birth_date, gender, marital_status, phone, email, address, status FROM participants WHERE id=? LIMIT 1',
            [existing[0].id]
          );
        }
        return ok(updated[0], 'Profil berhasil diperbarui.');
      }

      if (role === 'INSTRUKTUR') {
        const allowed = new Set(['full_name', 'phone', 'availability_json']);
        const clean = {};
        for (const [k, v] of Object.entries(data)) {
          if (allowed.has(k)) clean[k] = v === '' ? null : v;
        }
        // If columns don't exist yet, silently drop them to avoid MySQL error
        const cols = await tableColumns('instructors');
        const safeClean = Object.fromEntries(Object.entries(clean).filter(([k]) => cols.has(k)));
        if (!Object.keys(safeClean).length) return fail('Tidak ada field yang dapat diperbarui.', 422);
        const [existing] = await pool.query('SELECT id FROM instructors WHERE email = ? AND deleted_at IS NULL LIMIT 1', [session.email]);
        if (!existing[0]) return fail('Profil instruktur tidak ditemukan.', 404);
        const keys = Object.keys(safeClean);
        await pool.query(
          `UPDATE instructors SET ${keys.map(k => `\`${k}\`=?`).join(', ')} WHERE id=?`,
          [...keys.map(k => safeClean[k]), existing[0].id]
        );
        let updated;
        try {
          [updated] = await pool.query(
            'SELECT id, full_name, email, phone, status, availability_json FROM instructors WHERE id=? LIMIT 1',
            [existing[0].id]
          );
        } catch {
          [updated] = await pool.query(
            'SELECT id, full_name, email, phone, status FROM instructors WHERE id=? LIMIT 1',
            [existing[0].id]
          );
        }
        return ok(updated[0], 'Profil berhasil diperbarui.');
      }

      return fail('Endpoint ini hanya untuk peserta dan instruktur.', 403);
    }

    return await generic(route, request, new URL(request.url).searchParams);
  }
  catch (e) { return fail(e.message || 'Server error.', e.status || 500); }
}
export async function DELETE(request, context) {
  try { const { path = [] } = await context.params; return await generic(path.join('/'), request, new URL(request.url).searchParams); }
  catch (e) { return fail(e.message || 'Server error.', e.status || 500); }
}

export async function OPTIONS(request) {
  const requestOrigin = request?.headers?.get('origin') || null;
  return new Response(null, {
    status: 204,
    headers: {
      ...SECURITY_HEADERS,
      ...buildCorsHeaders(requestOrigin),
      'Access-Control-Allow-Methods': 'GET, POST, PUT, DELETE, OPTIONS',
      'Access-Control-Allow-Headers': 'Content-Type, Authorization, Accept',
      'Access-Control-Max-Age': '86400',
    },
  });
}
