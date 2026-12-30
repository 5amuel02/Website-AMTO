import React, { useState } from 'react';
import { useNavigate, Link } from 'react-router-dom';
import { apiFetch } from '../lib/api';

function getPasswordStrength(value) {
  const password = String(value || '');
  const requirements = {
    length: password.length >= 12,
    lowercase: /[a-z]/.test(password),
    uppercase: /[A-Z]/.test(password),
    number: /\d/.test(password),
    symbol: /[^A-Za-z0-9\s]/.test(password),
  };
  const score = Object.values(requirements).filter(Boolean).length;

  if (!password) return { label: '', color: 'transparent', score: 0, isStrong: false, requirements };
  if (score === 5) return { label: 'Kuat', color: '#16a34a', score, isStrong: true, requirements };
  if (score >= 3) return { label: 'Sedang', color: '#d97706', score, isStrong: false, requirements };
  return { label: 'Lemah', color: '#dc2626', score, isStrong: false, requirements };
}

const CLASS_OPTIONS = [
  'Reguler',
  'Matrikulasi Akademik',
  'Matrikulasi Experience',
];

const MAX_PAYMENT_PROOF_BYTES = 5 * 1024 * 1024;
const ALLOWED_PAYMENT_EXTS = ['.pdf', '.png', '.jpg', '.jpeg', '.webp'];

function Register() {
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [classType, setClassType] = useState('');
  const [paymentProof, setPaymentProof] = useState(null);
  const [showPassword, setShowPassword] = useState(false);
  const [showConfirmPassword, setShowConfirmPassword] = useState(false);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const passwordStrength = getPasswordStrength(password);
  const passwordsMatch = confirmPassword.length > 0 && password === confirmPassword;

  const handlePaymentFileChange = (e) => {
    const file = e.target.files?.[0] || null;
    setError('');
    if (!file) {
      setPaymentProof(null);
      return;
    }
    const lowerName = file.name.toLowerCase();
    const hasValidExt = ALLOWED_PAYMENT_EXTS.some(ext => lowerName.endsWith(ext));
    if (!hasValidExt) {
      setPaymentProof(null);
      e.target.value = '';
      setError('Format bukti pembayaran harus PDF, JPG, PNG, atau WEBP.');
      return;
    }
    if (file.size > MAX_PAYMENT_PROOF_BYTES) {
      setPaymentProof(null);
      e.target.value = '';
      setError('Ukuran file bukti pembayaran maksimal 5 MB.');
      return;
    }
    setPaymentProof(file);
  };

  const handleRegister = async (e) => {
    e.preventDefault();
    setError('');
    setMessage('');

    const cleanPhone = phone.trim();
    if (!/^[0-9+\-\s()]{8,20}$/.test(cleanPhone)) {
      setError('Nomor telepon tidak valid. Masukkan 8–20 digit angka.');
      return;
    }
    if (!passwordStrength.isStrong) {
      setError('Gunakan kata sandi kuat: minimal 12 karakter serta huruf kecil, huruf besar, angka, dan simbol.');
      return;
    }
    if (password !== confirmPassword) {
      setError('Sandi dan Ulang Sandi tidak cocok.');
      return;
    }
    if (!CLASS_OPTIONS.includes(classType)) {
      setError('Silakan pilih kelas terlebih dahulu.');
      return;
    }

    setLoading(true);

    try {
      const formData = new FormData();
      formData.append('name', name.trim());
      formData.append('phone', cleanPhone);
      formData.append('email', email.trim());
      formData.append('password', password);
      formData.append('confirm_password', confirmPassword);
      formData.append('class_type', classType);
      if (paymentProof) {
        formData.append('payment_proof', paymentProof);
      }

      const response = await apiFetch('/api/register', {
        method: 'POST',
        body: formData
      });

      const data = await response.json();

      if (data.success) {
        setMessage(data.message);
      } else {
        setError(data.message);
      }
    } catch {
      setError('Koneksi ke server gagal.');
    } finally {
      setLoading(false);
    }
  };

  const inputStyle = {
    width: '100%',
    padding: '12px 14px',
    borderRadius: '8px',
    border: '1px solid var(--border-color)',
    background: 'var(--background-main)',
    color: 'var(--text-main)',
    outline: 'none'
  };

  const labelStyle = {
    display: 'block',
    color: 'var(--text-muted)',
    fontSize: '0.9rem',
    fontWeight: '600',
    marginBottom: '0.5rem'
  };

  return (
    <div style={{ minHeight: '100vh', display: 'flex', flexDirection: 'column', background: 'var(--background-main)' }}>
      <nav style={{
        padding: '1rem 0', background: 'var(--surface-color)', backdropFilter: 'blur(16px)',
        borderBottom: '1px solid var(--border-color)', position: 'fixed', width: '100%', top: 0, zIndex: 50
      }}>
        <div style={{ maxWidth: '1200px', margin: '0 auto', padding: '0 2rem', display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
          <div style={{ display: 'flex', alignItems: 'center' }}>
            <Link to="/"><img src="/tatc.png" alt="Tel-U ATC Logo" style={{ height: '45px', objectFit: 'contain', filter: 'drop-shadow(0 0 2px rgba(255,255,255,0.8))' }} /></Link>
          </div>
          <div style={{ display: 'flex', gap: '2rem', alignItems: 'center' }}>
            <Link to="/" style={{ color: 'var(--text-main)', textDecoration: 'none', fontSize: '0.95rem', fontWeight: '500' }}>Home</Link>
            <Link to="/login" className="btn btn-primary" style={{ padding: '8px 20px', fontSize: '0.9rem' }}>Login</Link>
          </div>
        </div>
      </nav>

      <div style={{ flex: 1, display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '6rem 1.5rem 2.5rem', background: 'linear-gradient(135deg, rgba(239, 68, 68, 0.05), var(--background-main))' }}>
        <div style={{ width: '100%', maxWidth: '500px', padding: '2.5rem', textAlign: 'center', background: 'var(--surface-color)', borderRadius: '16px', boxShadow: '0 10px 25px -5px rgba(220, 38, 38, 0.1)' }}>
          <h2 style={{ color: 'var(--text-main)', fontSize: '1.5rem', fontWeight: '700', marginBottom: '2rem' }}>Register</h2>

          {error && <div style={{ background: 'rgba(220,38,38,0.1)', border: '1px solid #ef4444', color: '#ef4444', padding: '12px', borderRadius: '8px', marginBottom: '1.5rem', fontSize: '0.9rem', fontWeight: '500', textAlign: 'left' }}>{error}</div>}

          {message && (
            <div style={{ background: 'rgba(34, 197, 94, 0.1)', border: '1px solid #22c55e', color: '#15803d', padding: '12px', borderRadius: '8px', marginBottom: '1.5rem', fontSize: '0.9rem', fontWeight: '500', textAlign: 'left' }}>
              {message}
              <div style={{ marginTop: '1rem', textAlign: 'center' }}>
                <Link to="/login" className="btn btn-primary" style={{ padding: '8px 20px', fontSize: '0.9rem' }}>Ke Halaman Login</Link>
              </div>
            </div>
          )}

          {!message && (
            <form onSubmit={handleRegister} style={{ display: 'flex', flexDirection: 'column', gap: '1.15rem' }}>
              <div style={{ textAlign: 'left' }}>
                <label htmlFor="register-name" style={labelStyle}>Nama Panjang</label>
                <input id="register-name" type="text" value={name} onChange={e => setName(e.target.value)} placeholder="Masukkan nama lengkap sesuai identitas" required style={inputStyle} />
              </div>

              <div style={{ textAlign: 'left' }}>
                <label htmlFor="register-phone" style={labelStyle}>Nomor Telepon</label>
                <input id="register-phone" type="tel" value={phone} onChange={e => setPhone(e.target.value)} placeholder="Contoh: 081234567890" required style={inputStyle} />
              </div>

              <div style={{ textAlign: 'left' }}>
                <label htmlFor="register-email" style={labelStyle}>Email</label>
                <input id="register-email" type="email" value={email} onChange={e => setEmail(e.target.value)} placeholder="nama@email.com" required style={inputStyle} />
              </div>

              <div style={{ textAlign: 'left' }}>
                <label htmlFor="register-password" style={labelStyle}>Sandi</label>
                <div style={{ position: 'relative' }}>
                  <input id="register-password" type={showPassword ? 'text' : 'password'} value={password} onChange={e => setPassword(e.target.value)} required aria-describedby="password-strength password-rules" style={{ ...inputStyle, paddingRight: '88px', borderColor: password ? passwordStrength.color : 'var(--border-color)' }} />
                  <button type="button" onClick={() => setShowPassword(current => !current)} aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'} aria-pressed={showPassword} style={{ position: 'absolute', right: '10px', top: '50%', transform: 'translateY(-50%)', border: 'none', background: 'transparent', color: 'var(--primary-color)', cursor: 'pointer', fontSize: '0.8rem', fontWeight: '600', padding: '4px' }}>
                    {showPassword ? 'Sembunyikan' : 'Lihat'}
                  </button>
                </div>
                {password && (
                  <div id="password-strength" aria-live="polite" style={{ marginTop: '0.6rem' }}>
                    <div style={{ display: 'flex', gap: '4px', marginBottom: '0.35rem' }}>
                      {[1, 2, 3, 4, 5].map(level => <span key={level} style={{ height: '4px', flex: 1, borderRadius: '4px', background: level <= passwordStrength.score ? passwordStrength.color : 'var(--border-color)' }} />)}
                    </div>
                    <span style={{ color: passwordStrength.color, fontSize: '0.8rem', fontWeight: '600' }}>Kekuatan kata sandi: {passwordStrength.label}</span>
                  </div>
                )}
                <p id="password-rules" style={{ color: 'var(--text-muted)', fontSize: '0.78rem', lineHeight: 1.45, margin: '0.45rem 0 0' }}>Minimal 12 karakter, terdiri dari huruf kecil, huruf besar, angka, dan simbol.</p>
              </div>

              <div style={{ textAlign: 'left' }}>
                <label htmlFor="register-confirm-password" style={labelStyle}>Ulang Sandi</label>
                <div style={{ position: 'relative' }}>
                  <input id="register-confirm-password" type={showConfirmPassword ? 'text' : 'password'} value={confirmPassword} onChange={e => setConfirmPassword(e.target.value)} required style={{ ...inputStyle, paddingRight: '88px', borderColor: confirmPassword ? (passwordsMatch ? '#16a34a' : '#dc2626') : 'var(--border-color)' }} />
                  <button type="button" onClick={() => setShowConfirmPassword(current => !current)} aria-label={showConfirmPassword ? 'Sembunyikan ulang sandi' : 'Tampilkan ulang sandi'} aria-pressed={showConfirmPassword} style={{ position: 'absolute', right: '10px', top: '50%', transform: 'translateY(-50%)', border: 'none', background: 'transparent', color: 'var(--primary-color)', cursor: 'pointer', fontSize: '0.8rem', fontWeight: '600', padding: '4px' }}>
                    {showConfirmPassword ? 'Sembunyikan' : 'Lihat'}
                  </button>
                </div>
                {confirmPassword && (
                  <p style={{ color: passwordsMatch ? '#16a34a' : '#dc2626', fontSize: '0.78rem', fontWeight: '600', margin: '0.4rem 0 0' }}>
                    {passwordsMatch ? 'Sandi cocok.' : 'Sandi belum cocok.'}
                  </p>
                )}
              </div>

              <div style={{ textAlign: 'left' }}>
                <label htmlFor="register-class-type" style={labelStyle}>Pilih Kelas</label>
                <select id="register-class-type" value={classType} onChange={e => setClassType(e.target.value)} required style={inputStyle}>
                  <option value="">-- Pilih Kelas --</option>
                  {CLASS_OPTIONS.map(option => (
                    <option key={option} value={option}>{option}</option>
                  ))}
                </select>
              </div>

              <div style={{ textAlign: 'left', padding: '12px 14px', borderRadius: '8px', border: '1px dashed var(--border-color)', background: 'var(--background-main)' }}>
                <span style={{ ...labelStyle, marginBottom: '0.25rem' }}>Nomor Rekening</span>
                <div style={{ color: 'var(--text-main)', fontSize: '0.9rem', fontWeight: '600' }}>Menyusul</div>
                <p style={{ color: 'var(--text-muted)', fontSize: '0.78rem', margin: '0.25rem 0 0' }}>Informasi nomor rekening pembayaran resmi akan diumumkan menyusul.</p>
              </div>

              <div style={{ textAlign: 'left' }}>
                <label htmlFor="register-payment-proof" style={labelStyle}>Bukti Pembayaran <span style={{ fontWeight: '400' }}>(Opsional sementara)</span></label>
                <input id="register-payment-proof" type="file" accept=".pdf,.png,.jpg,.jpeg,.webp" onChange={handlePaymentFileChange} style={{ ...inputStyle, padding: '10px 12px', fontSize: '0.88rem' }} />
                <p style={{ color: 'var(--text-muted)', fontSize: '0.78rem', margin: '0.4rem 0 0' }}>
                  {paymentProof ? `File dipilih: ${paymentProof.name}` : 'Format PDF, JPG, PNG, atau WEBP (maksimal 5 MB).'}
                </p>
              </div>

              <button type="submit" className="btn btn-primary" disabled={loading || !passwordStrength.isStrong || !passwordsMatch} style={{ marginTop: '0.5rem', padding: '14px', width: '100%', fontSize: '1rem', fontWeight: '600' }}>
                {loading ? 'Processing...' : 'Buat Akun'}
              </button>
            </form>
          )}

          <p style={{ marginTop: '2rem', color: 'var(--text-muted)', fontSize: '0.95rem' }}>
            Sudah punya akun? <Link to="/login" style={{ color: 'var(--primary-color)', textDecoration: 'none', fontWeight: '600' }}>Login</Link>
          </p>
        </div>
      </div>
    </div>
  );
}

export default Register;
