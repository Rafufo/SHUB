<?php
if (is_numeric(substr($table_prefix,-4))) {
	// se è stato uno studente ad aver fatto il logout lo riporto sulla giusta pagina
	header("Location: ../school/student_login.php");
	exit;
}

include('_header.php');?>
<script src='../../js/sha256/forge-sha256.min.js'></script>
<style>
/* CulturaETS login skin (white-label over GAzie) */
:root{--ct-brand:#6a2c70;--ct-brand2:#b83b5e;--ct-ink:#1c2530;--ct-muted:#5b6675;--ct-line:#e7e9ee;--ct-bg:#f6f4f9}
html,body{height:100%}
body{background:linear-gradient(160deg,#efeaf3 0%,#f6f4f9 45%,#ffffff 100%) !important;font-family:system-ui,"Segoe UI",Roboto,Arial,sans-serif;color:var(--ct-ink)}
#loginbox{margin-top:6vh !important;max-width:420px;float:none !important;margin-left:auto !important;margin-right:auto !important}
#loginbox .panel{border:none;border-radius:16px;box-shadow:0 18px 50px rgba(106,44,112,.18);overflow:hidden}
#loginbox .panel-heading,#loginbox .panel-gazie{background:linear-gradient(135deg,var(--ct-brand),var(--ct-brand2)) !important;color:#fff !important;border:none;padding:22px 20px}
#loginbox .panel-title{font-size:1.15rem;font-weight:800;letter-spacing:.2px}
#loginbox .panel-body{padding:24px 22px 26px}
#loginbox .bg-info{background:transparent !important;color:var(--ct-muted);font-size:.9rem;margin-bottom:14px}
#loginbox .input-group{width:100%;display:flex}
#loginbox .input-group-addon{background:var(--ct-bg);border:1px solid var(--ct-line);border-right:none;color:var(--ct-brand);border-radius:10px 0 0 10px}
#loginbox .form-control{height:44px !important;border:1px solid var(--ct-line);border-left:none;border-radius:0 10px 10px 0;box-shadow:none}
#loginbox .form-control:focus{border-color:var(--ct-brand);outline:3px solid rgba(184,59,94,.15)}
#loginbox .btn-success{background:var(--ct-brand) !important;border:none;height:44px;padding:0 22px;border-radius:10px;font-weight:700;float:none !important}
#loginbox .btn-success:hover{background:#57224f !important}
#loginbox a{color:var(--ct-brand)}
.ct-brandline{font-weight:800;font-size:1.35rem;color:var(--ct-brand);letter-spacing:.3px;margin:0 0 2px}
.ct-brandline span{color:var(--ct-brand2)}
.ct-brandsub{color:var(--ct-muted);font-size:.85rem;margin:0 0 4px}
/* bottom controls row: forgot-link left, button right, no clipping */
#loginbox .panel-body > div[style*="padding-top:10px"]{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-top:6px}
#loginbox .controls,#loginbox .col-lg-10{width:auto !important;float:none !important;padding:0}
#loginbox .col-lg-2{width:auto !important;float:none !important;padding:0}
#loginbox .controls a{font-size:.85rem}
#loginbox #capsWarning{order:3;flex-basis:100%}
</style>
<form method="post" onsubmit="document.getElementById('login-password').value=forge_sha256(document.getElementById('login-password').value);" action="login_user.php" name="loginform" id="logform">
  <div id="loginbox" style="margin-top:5%;" class="mainbox animated fadeInDown col-sm-offset-4 col-sm-4">
      <div class="panel panel-info" >
          <div class="panel-heading panel-gazie">
              <div class="panel-title">
                  CulturaETS &middot; Accesso al gestionale
              </div>
              <div style="color: red; float:right; font-size: 100%; position: relative; top:-10px"></div>
          </div>
          <div style="padding-top:10px" class="panel-body" >
		<p class="ct-brandline">Cultura<span>ETS</span></p>
		<p class="ct-brandsub">Il gestionale SaaS per Enti del Terzo Settore e organizzazioni culturali.</p>
              <div class="bg-info">Inserisci le credenziali di accesso per iniziare:</div>
              <?php
              if (isset($login)) {
                  if ($login->errors) {
                      foreach ($login->errors as $error) {
                          echo '<div id="login-alert" class="alert alert-danger col-sm-12">';
                          echo $error;
                          echo '</div>';
                      }
                  }
                  if ($login->messages) {
                      foreach ($login->messages as $message) {
                          echo '<div id="login-alert" class="alert alert-success col-sm-12">';
                          echo $message;
                          echo '</div>';
                      }
                  }
              }
              ?>
              <div style="padding-bottom: 25px;" class="input-group">
                  <span class="input-group-addon"><i class="glyphicon glyphicon-user"></i></span>
                  <input id="user_name" type="text" name="user_name" required class="form-control" style="height: 34px;" placeholder="<?php echo WORDING_USERNAME; ?>" />
              </div>

              <div style="padding-bottom: 25px;" class="input-group">
                  <span class="input-group-addon"><i class="glyphicon glyphicon-lock"></i></span>
                  <input type="password" autocomplete="off" required style="height: 34px;" id="login-password" class="form-control" name="user_password" placeholder="<?php echo WORDING_PASSWORD; ?>">
              </div>
              <div id="capsWarning" class="alert alert-warning col-sm-12" style="display:none;">Blocco maiuscole attivato! Caps lock on! Bloqueo de mayusculas!</div>
              <div style="padding-top:10px">
                  <div class="col-lg-10 controls">
                      <a style="float:left;" href="login_password_reset.php"><?php echo WORDING_FORGOT_MY_PASSWORD; ?></a>
                  </div>
               <!--     <div class="col-sm-6">
                      <input  style="float:left;"  type="checkbox" id="user_rememberme" name="user_rememberme" value="1" />
                      <label for="user_rememberme"><?php // echo WORDING_REMEMBER_ME; ?></label>
                  </div> -->
                  <div class="col-lg-2">
                      <input style="float:right;" class="btn btn-success"  name="login" type="submit" value="<?php echo WORDING_LOGIN; ?>" >
                  </div>
              </div>
              <div style="padding-top:10px" class="form-group">
              <!--    <div class="col-sm-6 controls">
                      <a style="float:left;" href="login_register.php"><?php //echo WORDING_REGISTER_NEW_ADMIN; ?></a>
                  </div>-->
              </div>
          </div>
		<?php if (@checkSchool()) {
		?>
			<div style="padding-top:10px" class="panel-body" >
				<div style="padding-top:10px" class="form-group">
					<div class="col-sm-12 controls">
						<a href="../school/student_login.php" >
							<?php echo WORDING_LOGIN_AS_STUDENT; ?>
							<img src="../school/school.png">
						</a>
					</div>
				</div>

			</div>
		<?php }  ?>
      </div>
  </div>
</form>


<?php
include('_footer.php');

function checkSchool() {
    global $gTables;
    $exist_cr=gaz_dbi_query("SHOW TABLES LIKE '" . $gTables['classroom'] ."'");
    if (gaz_dbi_num_rows($exist_cr) >= 1){
        $ns = gaz_dbi_record_count($gTables['classroom'], 1);
        if ($ns >= 1) {
            return true;
        } else {
            return false;
        }
    } else {
        return false;
    }
}
?>
