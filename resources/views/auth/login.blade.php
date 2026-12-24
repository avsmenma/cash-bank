<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Log in Cash - Bank</title>

  <!-- Google Font: Source Sans Pro -->
  <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Source+Sans+Pro:300,400,400i,700&display=fallback">
  <!-- Font Awesome -->
  <link rel="stylesheet" href="{{ asset('adminLTE/plugins/fontawesome-free/css/all.min.css') }}">
  <!-- icheck bootstrap -->
  <link rel="stylesheet" href="{{ asset('adminLTE/plugins/icheck-bootstrap/icheck-bootstrap.min.css') }}">
  <!-- Theme style -->
  <link rel="stylesheet" href="{{ asset('adminLTE/dist/css/adminlte.min.css') }}">

<style>
  /* ===== VIDEO BACKGROUND ===== */
  #bg-video {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    z-index: -2;
  }

  /* Dark overlay for readability */
  body.login-page::before {
    content: '';
    position: fixed;
    top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(0, 0, 0, 0.25);
    z-index: -1;
  }

  body.login-page {
    background: #111 !important;
    background-image: none !important;
    min-height: 100vh;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
  }

  /* ===== GLASSMORPHISM CARD ===== */
  .login-box {
    position: relative;
    z-index: 1;
    width: 380px;
    max-width: 95vw;
  }

  .login-box .card {
    background: rgba(255, 255, 255, 0.12) !important;
    backdrop-filter: blur(20px) saturate(180%) !important;
    -webkit-backdrop-filter: blur(20px) saturate(180%) !important;
    border: 1px solid rgba(255, 255, 255, 0.25) !important;
    border-radius: 16px !important;
    box-shadow: 0 8px 32px rgba(0, 0, 0, 0.3) !important;
    overflow: hidden;
  }

  .login-box .card.card-outline {
    border-top: 3px solid rgba(40, 167, 69, 0.7) !important;
  }

  /* ===== CARD HEADER ===== */
  .login-box .card-header {
    background: transparent !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12) !important;
    padding: 1.5rem 1.25rem 1rem !important;
  }

  /* Logo drop-shadow */
  .login-box .card-header img {
    filter: drop-shadow(0 2px 8px rgba(0, 0, 0, 0.5));
  }

  /* Title "Cash Bank" */
  .login-box .card-header h1,
  .login-box .card-header h1 b {
    color: #ffffff !important;
  }
  .login-box .card-header h1 .text-success {
    color: #5bda7d !important;
  }

  /* ===== CARD BODY ===== */
  .login-box .card-body {
    padding: 1.25rem 1.5rem !important;
  }

  /* "Sign in to start your session" */
  .login-box .login-box-msg {
    color: rgba(255, 255, 255, 0.75) !important;
  }

  /* ===== INPUT FIELDS ===== */
  .login-box .form-control {
    background: rgba(255, 255, 255, 0.12) !important;
    border: 1px solid rgba(255, 255, 255, 0.25) !important;
    color: #ffffff !important;
    border-radius: 8px 0 0 8px !important;
    transition: border-color 0.3s, box-shadow 0.3s;
  }

  .login-box .form-control::placeholder {
    color: rgba(255, 255, 255, 0.45) !important;
  }

  .login-box .form-control:focus {
    background: rgba(255, 255, 255, 0.18) !important;
    border-color: rgba(91, 218, 125, 0.6) !important;
    box-shadow: 0 0 0 0.15rem rgba(40, 167, 69, 0.25) !important;
    color: #ffffff !important;
  }

  /* Input group append (icon containers) */
  .login-box .input-group-text {
    background: rgba(255, 255, 255, 0.10) !important;
    border: 1px solid rgba(255, 255, 255, 0.25) !important;
    border-left: none !important;
    color: rgba(255, 255, 255, 0.7) !important;
    border-radius: 0 8px 8px 0 !important;
  }

  .login-box .input-group-text .fas,
  .login-box .input-group-text .far {
    color: rgba(255, 255, 255, 0.7) !important;
  }

  /* ===== CHECKBOX "Remember Me" ===== */
  .login-box .icheck-primary label,
  .login-box label {
    color: rgba(255, 255, 255, 0.85) !important;
  }

  /* ===== SIGN IN BUTTON ===== */
  .login-box .btn-success {
    background-color: #28a745 !important;
    border-color: #28a745 !important;
    border-radius: 8px !important;
    font-weight: 600;
    letter-spacing: 0.3px;
    padding: 0.5rem 1rem !important;
    box-shadow: 0 0 15px rgba(40, 167, 69, 0.4) !important;
    transition: all 0.3s ease;
  }

  .login-box .btn-success:hover {
    background-color: #218838 !important;
    box-shadow: 0 0 25px rgba(40, 167, 69, 0.6) !important;
    transform: translateY(-1px);
  }

  /* ===== ALERTS ===== */
  .login-box .alert-danger {
    background: rgba(220, 53, 69, 0.25) !important;
    border-color: rgba(220, 53, 69, 0.4) !important;
    color: #ff8a98 !important;
    border-radius: 8px !important;
  }

  .login-box .text-danger {
    color: #ff8a98 !important;
  }

  .login-box .alert-login {
    font-size: 0.9rem;
    padding: 0.55rem 0.9rem;
    animation: shake 0.35s ease;
  }

  @keyframes shake {
    0%, 100% { transform: translateX(0); }
    25% { transform: translateX(-5px); }
    75% { transform: translateX(5px); }
  }

  .login-box .form-control.is-invalid {
    border-color: rgba(220, 53, 69, 0.7) !important;
    background-image: none !important;
  }

  /* ===== SHOW/HIDE PASSWORD CURSOR ===== */
  .login-box .show-password {
    cursor: pointer;
  }

  /* ===== RESPONSIVE ===== */
  @media (max-width: 576px) {
    .login-box {
      width: 100%;
      padding: 0 12px;
    }
  }

  /* ===== PERMANENT DESKTOP DOWNLOAD MODAL ===== */
  #desktopDownloadModal {
    z-index: 1060 !important;
  }

  .modal-backdrop {
    z-index: 1050 !important;
  }

  #desktopDownloadModal .modal-content {
    background: linear-gradient(160deg, rgba(11, 25, 44, 0.96), rgba(13, 59, 110, 0.94)) !important;
    backdrop-filter: blur(24px) saturate(180%) !important;
    -webkit-backdrop-filter: blur(24px) saturate(180%) !important;
    border: 1px solid rgba(147, 197, 253, 0.35) !important;
    border-radius: 18px !important;
    box-shadow: 0 20px 56px rgba(0, 0, 0, 0.72) !important;
    color: #ffffff;
    overflow: hidden;
  }

  #desktopDownloadModal .modal-header {
    background: rgba(255, 255, 255, 0.05) !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12) !important;
    padding: 1.15rem 1.5rem !important;
    align-items: center;
  }

  #desktopDownloadModal .modal-title {
    color: #ffffff;
    font-weight: 700;
    font-size: 1.08rem;
    display: flex;
    align-items: center;
    gap: 0.55rem;
    letter-spacing: 0.2px;
  }

  #desktopDownloadModal .close {
    color: rgba(255, 255, 255, 0.75);
    text-shadow: none;
    opacity: 0.85;
    transition: all 0.2s ease;
    font-size: 1.5rem;
    line-height: 1;
    padding: 0.4rem;
  }

  #desktopDownloadModal .close:hover {
    color: #ffffff;
    opacity: 1;
    transform: scale(1.12);
  }

  .desktop-beta-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    background: rgba(245, 158, 11, 0.2);
    border: 1px solid rgba(251, 191, 36, 0.55);
    color: #fde68a;
    font-size: 0.74rem;
    font-weight: 700;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    padding: 0.32rem 0.85rem;
    border-radius: 999px;
  }

  .desktop-hero-icon {
    width: 60px;
    height: 60px;
    border-radius: 16px;
    margin: 0 auto 0.85rem;
    background: rgba(29, 104, 240, 0.22);
    border: 1px solid rgba(147, 197, 253, 0.4);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.75rem;
    color: #93c5fd;
    box-shadow: 0 8px 24px rgba(29, 104, 240, 0.28);
  }

  .desktop-subtitle {
    font-size: 1rem;
    font-weight: 600;
    color: #dbeafe;
    margin-bottom: 1.15rem;
  }

  .btn-download-desktop {
    background: linear-gradient(135deg, #1d68f0, #0d47a1) !important;
    border: 1px solid rgba(147, 197, 253, 0.45) !important;
    border-radius: 12px !important;
    color: #ffffff !important;
    font-weight: 700;
    font-size: 0.98rem;
    letter-spacing: 0.3px;
    padding: 0.75rem 1.5rem !important;
    box-shadow: 0 6px 22px rgba(29, 104, 240, 0.48) !important;
    transition: all 0.22s ease;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.55rem;
  }

  .btn-download-desktop:hover {
    background: linear-gradient(135deg, #2563eb, #1d4ed8) !important;
    box-shadow: 0 8px 28px rgba(37, 99, 235, 0.65) !important;
    transform: translateY(-1px);
    color: #ffffff !important;
  }

  .desktop-note-box {
    background: rgba(255, 255, 255, 0.07);
    border: 1px solid rgba(147, 197, 253, 0.22);
    border-radius: 12px;
    padding: 0.9rem 1.05rem;
    margin-top: 1.15rem;
    text-align: left;
    font-size: 0.84rem;
    line-height: 1.55;
    color: rgba(255, 255, 255, 0.88);
  }

  .desktop-note-box strong {
    color: #fde68a;
  }

  #desktopDownloadModal .btn-continue-web {
    background: rgba(255, 255, 255, 0.1) !important;
    border: 1px solid rgba(255, 255, 255, 0.22) !important;
    border-radius: 10px !important;
    color: rgba(255, 255, 255, 0.92) !important;
    font-weight: 600;
    font-size: 0.88rem;
    padding: 0.55rem 1.2rem !important;
    transition: all 0.2s ease;
  }

  #desktopDownloadModal .btn-continue-web:hover {
    background: rgba(255, 255, 255, 0.18) !important;
    color: #ffffff !important;
  }

  .login-desktop-trigger {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.45rem;
    margin-top: 0.85rem;
    padding: 0.5rem 0.75rem;
    border-radius: 8px;
    background: rgba(29, 104, 240, 0.22);
    border: 1px solid rgba(147, 197, 253, 0.35);
    color: #dbeafe !important;
    font-size: 0.82rem;
    font-weight: 600;
    text-decoration: none !important;
    transition: all 0.2s ease;
  }

  .login-desktop-trigger:hover {
    background: rgba(29, 104, 240, 0.38);
    color: #ffffff !important;
  }
</style>

<body class="hold-transition login-page">

<!-- Video Background -->
<video autoplay muted loop playsinline id="bg-video">
    <source src="{{ asset('images/animasi_login_page.mp4') }}" type="video/mp4">
</video>
<div class="login-box">
  <div class="card card-outline card-success">
    <div class="card-header text-center">
        <img src="{{ asset('images/logoPTPNNew.png') }}" alt="logo PTP" width="100" height="100" >
        <h1 class="tittle mb-2 fs-3 fs-md-2 fw-bold mt-4"><b>Cash<span class="text-success"> Bank</span></b></h1>
    </div>
    <div class="card-body">
        @if(session('failed'))
        <div class="alert alert-danger alert-login mb-3">
          <i class="fas fa-exclamation-circle mr-1"></i> {{ session('failed') }}
        </div>
        @endif
          <p class="login-box-msg">Sign in to start your session</p>

          <form action="/login" method="post">
            @csrf
            <div class="input-group mb-1">
              <input type="text" name="username" class="form-control @error('username') is-invalid @enderror"
                     placeholder="Username" value="{{ old('username') }}">
              <div class="input-group-append">
                <div class="input-group-text">
                  <span class="fas fa-user"></span>
                </div>
              </div>
            </div>
            @error('username')
            <small class="text-danger d-block mb-2"><i class="fas fa-exclamation-circle mr-1"></i>{{ $message }}</small>
            @enderror
            <div class="input-group mb-1 mt-3">
              <input type="password" name="password" class="form-control @error('password') is-invalid @enderror"
                     placeholder="Password" id="password">
              <div class="input-group-append show-password" title="Lihat / sembunyikan password">
                <div class="input-group-text">
                  <span class="fas fa-eye" id="password-eye"></span>
                </div>
              </div>
            </div>
            @error('password')
            <small class="text-danger d-block mb-2"><i class="fas fa-exclamation-circle mr-1"></i>{{ $message }}</small>
            @enderror
            <div class="row mt-2 mb-2">
              <div class="col-8">
                <div class="icheck-primary">
                  <input type="checkbox" id="remember" name="remember">
                  <label for="remember">
                    Remember Me
                  </label>
                </div>
              </div>
            </div>
            <button type="submit" class="btn btn-success btn-block">Sign In</button>
          </form>

          <a href="{{ route('desktop.download') }}" class="login-desktop-trigger" download>
            <i class="fab fa-windows"></i>
            <span>Unduh Cash Bank Versi Desktop (Windows)</span>
          </a>
         

      <!-- <div class="social-auth-links text-center mt-2 mb-3">
        <a href="#" class="btn btn-block btn-primary">
          <i class="fab fa-facebook mr-2"></i> Sign in using Facebook
        </a>
        <a href="#" class="btn btn-block btn-danger">
          <i class="fab fa-google-plus mr-2"></i> Sign in using Google+
        </a>
      </div> -->
      <!-- /.social-auth-links -->

      <!-- <p class="mb-1">
        <a href="forgot-password.html') }}>I forgot my password</a>
      </p>
      <p class="mb-0">
        <a href="register.html') }} class="text-center">Register a new membership</a>
      </p>
    </div> -->
    </div>
    <!-- /.card-body -->
  </div>
  <!-- /.card -->
</div>
<!-- /.login-box -->

<!-- Modal Permanen Unduh Cash Bank Versi Desktop (Windows) -->
<div class="modal fade" id="desktopDownloadModal" tabindex="-1" role="dialog" aria-labelledby="desktopDownloadModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document" style="max-width: 470px;">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="desktopDownloadModalLabel">
          <i class="fab fa-windows" style="color: #93c5fd;"></i>
          <span>Cash Bank PTPN Versi Desktop (Windows)</span>
        </h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Tutup">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body text-center px-4 pt-4 pb-3">
        <div class="desktop-hero-icon">
          <i class="fab fa-windows"></i>
        </div>
        <div class="mb-2">
          <span class="desktop-beta-badge">
            <i class="fas fa-flask"></i> Tahap Pengembangan
          </span>
        </div>
        <p class="desktop-subtitle mt-2">
          Performa lebih cepat dan stabil
        </p>
        <a href="{{ route('desktop.download') }}" class="btn btn-download-desktop btn-block" id="btnDownloadDesktop" download>
          <i class="fas fa-download"></i>
          <span>Klik untuk Unduh</span>
        </a>
        <div class="mt-2" style="font-size: 0.78rem; color: rgba(219, 234, 254, 0.85); line-height: 1.45;">
          Ekstrak file <strong>.zip</strong>, jalankan <strong>Cash-Bank-PTPN-Setup.exe</strong>. Jika muncul peringatan Windows, klik <strong>More info &rarr; Run anyway</strong>.
        </div>
        <div class="desktop-note-box">
          <i class="fas fa-info-circle mr-1" style="color: #93c5fd;"></i>
          <strong>Catatan:</strong> Cash Bank Desktop masih dalam tahap pengembangan. Seluruh data tersinkronisasi secara realtime dengan server resmi Cash Bank. Jika mengalami kendala, Anda tetap dapat menggunakan versi website kapan saja.
        </div>
      </div>
      <div class="modal-footer border-0 px-4 pb-4 pt-1">
        <button type="button" class="btn btn-continue-web btn-block mt-0" data-dismiss="modal">
          Lanjutkan Login di Website
        </button>
      </div>
    </div>
  </div>
</div>

<!-- jQuery -->
<script src="{{ asset('adminLTE/plugins/jquery/jquery.min.js') }}"></script>
<!-- Bootstrap 4 -->
<script src="{{ asset('adminLTE/plugins/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
<!-- AdminLTE App -->
<script src="{{ asset('adminLTE/dist/js/adminlte.min.js') }}"></script>


<script>
    // ===== Popup Permanen Unduh Cash Bank Desktop (muncul di setiap kunjungan halaman login) =====
    $(document).ready(function() {
        $('#desktopDownloadModal').appendTo('body').modal({
            backdrop: true,
            keyboard: true,
            show: true
        });

        $('#desktopDownloadModal').on('hidden.bs.modal', function () {
            $('input[name="username"]').focus();
        });
    });

    // ===== Ingat username & password (Remember Me) =====
    // Disimpan di localStorage browser saat login dengan Remember Me dicentang,
    // supaya form terisi otomatis lagi setelah logout.
    (function(){
        var $user = $('input[name=username]');
        var savedU = localStorage.getItem('cb_login_u');
        var savedP = localStorage.getItem('cb_login_p');
        if (savedU !== null && $user.val() === '') {
            $user.val(savedU);
        }
        if (savedP !== null) {
            try { $('#password').val(atob(savedP)); } catch (e) {}
        }
        if (savedU !== null || savedP !== null) {
            $('#remember').prop('checked', true);
        }
        $('form').on('submit', function(){
            if ($('#remember').is(':checked')) {
                localStorage.setItem('cb_login_u', $user.val());
                try { localStorage.setItem('cb_login_p', btoa($('#password').val())); } catch (e) {}
            } else {
                localStorage.removeItem('cb_login_u');
                localStorage.removeItem('cb_login_p');
            }
        });
    })();

    $('.show-password').on('click',function(){
        if($('#password').attr('type') == 'password'){
            $('#password').attr('type', 'text');
            $('#password-eye').attr('class', 'fas fa-eye-slash');
        }else{
            $('#password').attr('type', 'password');
            $('#password-eye').attr('class', 'fas fa-eye');
        }
    })
</script>
</body>
</html>