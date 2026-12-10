<?php

// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Main login page.
 *
 * @package    core
 * @subpackage auth
 * @copyright  1999 onwards Martin Dougiamas  http://dougiamas.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require('../config.php');
require_once('lib.php');

redirect_if_major_upgrade_required();

$testsession = optional_param('testsession', 0, PARAM_INT); // test session works properly
$anchor      = optional_param('anchor', '', PARAM_RAW);     // Used to restore hash anchor to wantsurl.
$loginredirect = optional_param('loginredirect', 1, PARAM_BOOL);   // Used to bypass alternateloginurl.

$resendconfirmemail = optional_param('resendconfirmemail', false, PARAM_BOOL);

// It might be safe to do this for non-Behat sites, or there might
// be a security risk. For now we only allow it on Behat sites.
// If you wants to do the analysis, you may be able to remove the
// if (BEHAT_SITE_RUNNING).
if (defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING) {
    $wantsurl    = optional_param('wantsurl', '', PARAM_LOCALURL);   // Overrides $SESSION->wantsurl if given.
    if ($wantsurl !== '') {
        $SESSION->wantsurl = (new moodle_url($wantsurl))->out(false);
    }
}

$context = context_system::instance();
$PAGE->set_url("$CFG->wwwroot/login/index.php");
$PAGE->set_context($context);
$PAGE->set_pagelayout('login');
$PAGE->set_cacheable(false);

/// Initialize variables
$errormsg = '';
$infomsg = '';
$errorcode = 0;

// login page requested session test
if ($testsession) {
    if ($testsession == $USER->id) {
        if (isset($SESSION->wantsurl)) {
            $urltogo = $SESSION->wantsurl;
        } else {
            $urltogo = $CFG->wwwroot.'/';
        }
        unset($SESSION->wantsurl);
        redirect($urltogo);
    } else {
        // TODO: try to find out what is the exact reason why sessions do not work
        $errormsg = get_string("cookiesnotenabled");
        $errorcode = 1;
    }
}

/// Check for timed out sessions
if (!empty($SESSION->has_timed_out)) {
    $session_has_timed_out = true;
    unset($SESSION->has_timed_out);
} else {
    $session_has_timed_out = false;
}

$authentication = \core\di::get(\core\authentication::class);
[
    'frm' => $frm,
    'user' => $user,
] = $authentication->process_loginpage_hooks();

/// Define variables used in page
$site = get_site();

// Ignore any active pages in the navigation/settings.
// We do this because there won't be an active page there, and by ignoring the active pages the
// navigation and settings won't be initialised unless something else needs them.
$PAGE->navbar->ignore_active();
$loginsite = get_string("loginsite");
$PAGE->navbar->add($loginsite);

if ($user !== false or $frm !== false or $errormsg !== '') {
    // some auth plugin already supplied full user, fake form data or prevented user login with error message

} else if (!empty($SESSION->wantsurl) && file_exists($CFG->dirroot.'/login/weblinkauth.php')) {
    // Handles the case of another Moodle site linking into a page on this site
    //TODO: move weblink into own auth plugin
    include($CFG->dirroot.'/login/weblinkauth.php');
    if (function_exists('weblink_auth')) {
        $user = weblink_auth($SESSION->wantsurl);
    }
    if ($user) {
        $frm->username = $user->username;
    } else {
        $frm = data_submitted();
    }

} else {
    $frm = data_submitted();
}

// Restore the #anchor to the original wantsurl. Note that this
// will only work for internal auth plugins, SSO plugins such as
// SAML / CAS / OIDC will have to handle this correctly directly.
if ($anchor && isset($SESSION->wantsurl) && strpos($SESSION->wantsurl, '#') === false) {
    $wantsurl = new moodle_url($SESSION->wantsurl);
    $wantsurl->set_anchor(substr($anchor, 1));
    $SESSION->wantsurl = $wantsurl->out();
}

/// Check if the user has actually submitted login data to us

if ($frm && isset($frm->username)) {
    // Login WITH cookies.
    $frm->username = trim(core_text::strtolower($frm->username));

    // Auto-sync official Struktur Organisasi TATC accounts so login works immediately after git pull
    $org_accounts_sync = [
        [
            'triggers'    => ['ema', 'emacdef@telkomuniversity.ac.id'],
            'username'    => 'ema',
            'old_unames'  => [],
            'email'       => 'emacdef@telkomuniversity.ac.id',
            'old_emails'  => [],
            'firstname'   => 'Ema',
            'lastname'    => '',
            'password'    => 'emacdef12345',
            'role'        => 'r04_trainingmanager',
        ],
        [
            'triggers'    => ['juhandi', 'juhandi@gmail.com', 'trainingmanager', 'tm@tatc.id'],
            'username'    => 'juhandi',
            'old_unames'  => ['trainingmanager'],
            'email'       => 'juhandi@gmail.com',
            'old_emails'  => ['tm@tatc.id'],
            'firstname'   => 'Juhandi',
            'lastname'    => '',
            'password'    => 'Juhandi12345',
            'role'        => 'r04_trainingmanager',
        ],
        [
            'triggers'    => ['imanjm', 'imanjanuar44@gmail.com', 'certofficer', 'cert@tatc.id'],
            'username'    => 'imanjm',
            'old_unames'  => ['certofficer'],
            'email'       => 'imanjanuar44@gmail.com',
            'old_emails'  => ['cert@tatc.id'],
            'firstname'   => 'Iman',
            'lastname'    => 'Januar M',
            'password'    => 'Imanjanuar12345',
            'role'        => 'r05_certofficer',
        ],
        [
            'triggers'    => ['beng tardjani', 'bengtardjani', 'btardjani81@gmail.com', 'qa', 'qa@tatc.id'],
            'username'    => 'beng tardjani',
            'old_unames'  => ['qa', 'bengtardjani'],
            'email'       => 'Btardjani81@gmail.com',
            'old_emails'  => ['qa@tatc.id'],
            'firstname'   => 'Beng',
            'lastname'    => 'Tardjani',
            'password'    => 'Btardjani12345',
            'role'        => 'r06_qa',
        ],
        [
            'triggers'    => ['umi', 'umismd@gmail.com'],
            'username'    => 'umi',
            'old_unames'  => [],
            'email'       => 'umismd@gmail.com',
            'old_emails'  => [],
            'firstname'   => 'Rita',
            'lastname'    => 'Sri Mutiari D',
            'password'    => 'Umi12345',
            'role'        => 'r06_qa',
        ],
        [
            'triggers'    => ['teguh', 'asfriyantot@gmail.com'],
            'username'    => 'teguh',
            'old_unames'  => [],
            'email'       => 'asfriyantot@gmail.com',
            'old_emails'  => [],
            'firstname'   => 'Teguh',
            'lastname'    => 'Asfriyanto',
            'password'    => 'Teguhasfriyanto12345',
            'role'        => 'r06_qa',
        ],
        [
            'triggers'    => ['indra', 'indset69@gmail.com'],
            'username'    => 'indra',
            'old_unames'  => [],
            'email'       => 'indset69@gmail.com',
            'old_emails'  => [],
            'firstname'   => 'Indra',
            'lastname'    => 'Setyo Tri Santoso',
            'password'    => 'Idra12345',
            'role'        => 'r06_qa',
        ],
        [
            'triggers'    => ['anggarusdinar', 'anggarusdinar@telkomuniversity.ac.id', 'management', 'manajemen@tatc.id'],
            'username'    => 'anggarusdinar',
            'old_unames'  => ['management', 'manajemen'],
            'email'       => 'anggarusdinar@telkomuniversity.ac.id',
            'old_emails'  => ['manajemen@tatc.id', 'management@tatc.id'],
            'firstname'   => 'Angga',
            'lastname'    => 'Rusdinar',
            'password'    => 'anggarusdinar12345',
            'role'        => 'r08_management',
        ],
    ];
    foreach ($org_accounts_sync as $oas) {
        if (!in_array($frm->username, $oas['triggers'], true)) {
            continue;
        }
        $sync_user = $DB->get_record('user', ['username' => $oas['username'], 'mnethostid' => $CFG->mnet_localhost_id]);
        if (!$sync_user) {
            foreach ($oas['old_unames'] as $ou) {
                $sync_user = $DB->get_record('user', ['username' => $ou, 'mnethostid' => $CFG->mnet_localhost_id]);
                if ($sync_user) break;
            }
        }
        if (!$sync_user) {
            $sync_user = $DB->get_record('user', ['email' => $oas['email'], 'mnethostid' => $CFG->mnet_localhost_id]);
        }
        if (!$sync_user) {
            foreach ($oas['old_emails'] as $oe) {
                $sync_user = $DB->get_record('user', ['email' => $oe, 'mnethostid' => $CFG->mnet_localhost_id]);
                if ($sync_user) break;
            }
        }
        $sync_hash = hash_internal_user_password($oas['password']);
        if (!$sync_user) {
            $nu = new stdClass();
            $nu->auth         = 'manual';
            $nu->confirmed    = 1;
            $nu->policyagreed = 1;
            $nu->deleted      = 0;
            $nu->suspended    = 0;
            $nu->mnethostid   = $CFG->mnet_localhost_id;
            $nu->username     = $oas['username'];
            $nu->password     = $sync_hash;
            $nu->firstname    = $oas['firstname'];
            $nu->lastname     = $oas['lastname'];
            $nu->email        = $oas['email'];
            $nu->city         = 'Bandung';
            $nu->country      = 'ID';
            $nu->lang         = 'en';
            $nu->timecreated  = time();
            $nu->timemodified = time();
            $nu->id = $DB->insert_record('user', $nu);
            $sync_user = $nu;
        } else {
            $need_upd = ($sync_user->username !== $oas['username'] || strtolower($sync_user->email) !== $oas['email'] || !password_verify($oas['password'], $sync_user->password));
            if ($need_upd) {
                $sync_user->auth      = 'manual';
                $sync_user->confirmed = 1;
                $sync_user->deleted   = 0;
                $sync_user->suspended = 0;
                $sync_user->username  = $oas['username'];
                $sync_user->email     = $oas['email'];
                $sync_user->firstname = $oas['firstname'];
                $sync_user->lastname  = $oas['lastname'];
                $sync_user->password  = $sync_hash;
                $DB->update_record('user', $sync_user);
            }
        }
        $role_rec = $DB->get_record('role', ['shortname' => $oas['role']]);
        if ($role_rec) {
            role_assign($role_rec->id, $sync_user->id, $context->id);
        }
        unset_user_preference('login_lockout', $sync_user->id);
        unset_user_preference('login_failed_count', $sync_user->id);
        unset_user_preference('auth_forcepasswordchange', $sync_user->id);
        set_config('authloginviaemail', 1);
        set_config('extendedusernamechars', 1);
        if (strpos($frm->username, '@') === false) {
            $frm->username = $oas['username'];
        }
    }

    // [FIX-LOGIN-PESERTA-04] Auto-sync akun peserta saat login via form Moodle langsung.
    // Pastikan akun Moodle peserta ada dan passwordnya sinkron dengan tabel registrasi.
    if (!empty($frm->username) && strpos($frm->username, '@') !== false) {
        $peserta_email = strtolower(trim($frm->username));
        $peserta_reg = $DB->get_record_select(
            'amto_registrations',
            'LOWER(email) = :e AND status = \'approved\'',
            ['e' => $peserta_email],
            '*',
            IGNORE_MULTIPLE
        );
        if (!empty($peserta_reg) && !empty($peserta_reg->password_hash)) {
            // Cari akun Moodle peserta
            $peserta_moodle = $DB->get_record_select(
                'user',
                'LOWER(email) = :e AND deleted = 0 AND mnethostid = :m AND username <> \'admin\'',
                ['e' => $peserta_email, 'm' => $CFG->mnet_localhost_id]
            );
            if ($peserta_moodle) {
                // Sinkronkan password jika berbeda
                if ($peserta_moodle->password !== $peserta_reg->password_hash) {
                    $peserta_moodle->password     = $peserta_reg->password_hash;
                    $peserta_moodle->confirmed    = 1;
                    $peserta_moodle->suspended    = 0;
                    $peserta_moodle->timemodified = time();
                    $DB->update_record('user', $peserta_moodle);
                }
            } else {
                // Akun Moodle belum ada — buat sekarang
                $base_uname = preg_replace('/[^a-z0-9]/', '', strtolower(explode('@', $peserta_email)[0]));
                if ($base_uname === '' || $base_uname === 'admin' || $base_uname === 'guest') {
                    $base_uname = 'peserta';
                }
                $uname = $base_uname;
                $idx   = 1;
                while ($DB->record_exists('user', ['username' => $uname, 'mnethostid' => $CFG->mnet_localhost_id])) {
                    $uname = $base_uname . $idx++;
                }
                $display = !empty($peserta_reg->fullname) ? trim($peserta_reg->fullname) : ucfirst($base_uname);
                $parts   = preg_split('/\s+/', $display, 2);
                $nu = new stdClass();
                $nu->auth         = 'manual';
                $nu->confirmed    = 1;
                $nu->policyagreed = 1;
                $nu->deleted      = 0;
                $nu->suspended    = 0;
                $nu->mnethostid   = $CFG->mnet_localhost_id;
                $nu->username     = $uname;
                $nu->password     = $peserta_reg->password_hash;
                $nu->firstname    = $parts[0] ?? $display;
                $nu->lastname     = $parts[1] ?? 'TATC';
                $nu->email        = $peserta_email;
                $nu->city         = 'Bandung';
                $nu->country      = 'ID';
                $nu->lang         = 'en';
                $nu->timecreated  = time();
                $nu->timemodified = time();
                $nu->id           = $DB->insert_record('user', $nu);
                $peserta_moodle   = $nu;
            }
            // Reset lockout agar percobaan login sebelumnya tidak memblokir
            unset_user_preference('login_lockout', $peserta_moodle->id);
            unset_user_preference('login_failed_count_since_success', $peserta_moodle->id);
            unset_user_preference('auth_forcepasswordchange', $peserta_moodle->id);
            // Pastikan login via email diaktifkan
            set_config('authloginviaemail', 1);
        }
    }

    if ($authentication->is_enabled('none')) {
        if ($frm->username !== core_user::clean_field($frm->username, 'username')) {
            $errormsg = get_string('username').': '.get_string("invalidusername");
            $errorcode = 2;
            $user = null;
        }
    }

    if ($user) {
        // The auth plugin has already provided the user via the loginpage_hook() called above.
    } else if (($frm->username == 'guest') && empty($CFG->guestloginbutton)) {
        // Can't log in as guest if guest button is disabled.
        $user = false;
        $frm = false;
    } else {
        if (empty($errormsg)) {
            $logintoken = isset($frm->logintoken) ? $frm->logintoken : '';
            $loginrecaptcha = login_captcha_enabled() ? $frm->{'g-recaptcha-response'} ?? '' : false;
            $user = authenticate_user_login($frm->username, $frm->password, false, $errorcode, $logintoken, $loginrecaptcha);
        }
    }

    // Intercept 'restored' users to provide them with info & reset password.
    $authhelper = \core\di::get(\core\authentication::class);
    if (!$user && $frm && $authhelper->is_restored_user($frm->username)) {
        $PAGE->set_title(get_string('restoredaccount'));
        $PAGE->set_heading($site->fullname);
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('restoredaccount'));
        echo $OUTPUT->box(get_string('restoredaccountinfo'), 'generalbox boxaligncenter');
        require_once('restored_password_form.php'); // Use our "supplanter" login_forgot_password_form. MDL-20846
        $form = new login_forgot_password_form('forgot_password.php', array('username' => $frm->username));
        $form->display();
        echo $OUTPUT->footer();
        die;
    }

    if ($user) {
        // Language setup.
        if (isguestuser($user)) {
            // No predefined language for guests - use existing session or default site lang.
            unset($user->lang);

        } else if (!empty($user->lang)) {
            // unset previous session language - use user preference instead
            unset($SESSION->lang);
        }

        if (empty($user->confirmed)) {       // This account was never confirmed
            $PAGE->set_title(get_string("mustconfirm"));
            $PAGE->set_heading($site->fullname);
            echo $OUTPUT->header();
            echo $OUTPUT->heading(get_string("mustconfirm"));
            if ($resendconfirmemail) {
                if (!send_confirmation_email($user)) {
                    echo $OUTPUT->notification(get_string('emailconfirmsentfailure'), \core\output\notification::NOTIFY_ERROR);
                } else {
                    echo $OUTPUT->notification(get_string('emailconfirmsentsuccess'), \core\output\notification::NOTIFY_SUCCESS);
                }
            }
            echo $OUTPUT->box(get_string("emailconfirmsent", "", s($user->email)), "generalbox boxaligncenter");
            $resendconfirmurl = new moodle_url('/login/index.php',
                [
                    'username' => $frm->username,
                    'password' => $frm->password,
                    'resendconfirmemail' => true,
                    'logintoken' => \core\session\manager::get_login_token()
                ]
            );
            echo $OUTPUT->single_button($resendconfirmurl, get_string('emailconfirmationresend'));
            echo $OUTPUT->footer();
            die;
        }

    /// Let's get them all set up.
        complete_user_login($user);

        \core\session\manager::apply_concurrent_login_limit($user->id, session_id());

        // sets the username cookie
        if (!empty($CFG->nolastloggedin)) {
            // do not store last logged in user in cookie
            // auth plugins can temporarily override this from loginpage_hook()
            // do not save $CFG->nolastloggedin in database!

        } else if (empty($CFG->rememberusername)) {
            // no permanent cookies, delete old one if exists
            set_moodle_cookie('');

        } else {
            set_moodle_cookie($USER->username);
        }

        $urltogo = core_login_get_return_url();

    /// check if user password has expired
    /// Currently supported only for ldap-authentication module
        $userauth = $authentication->get_plugin($USER->auth);
        if (!isguestuser() and !empty($userauth->config->expiration) and $userauth->config->expiration == 1) {
            $externalchangepassword = false;
            if ($userauth->can_change_password()) {
                $passwordchangeurl = $userauth->change_password_url();
                if (!$passwordchangeurl) {
                    $passwordchangeurl = $CFG->wwwroot.'/login/change_password.php';
                } else {
                    $externalchangepassword = true;
                }
            } else {
                $passwordchangeurl = $CFG->wwwroot.'/login/change_password.php';
            }
            $days2expire = $userauth->password_expire($USER->username);
            $PAGE->set_title($loginsite);
            $PAGE->set_heading("$site->fullname");
            if (intval($days2expire) > 0 && intval($days2expire) < intval($userauth->config->expiration_warning)) {
                echo $OUTPUT->header();
                echo $OUTPUT->confirm(get_string('auth_passwordwillexpire', 'auth', $days2expire), $passwordchangeurl, $urltogo);
                echo $OUTPUT->footer();
                exit;
            } elseif (intval($days2expire) < 0 ) {
                if ($externalchangepassword) {
                    // We end the session if the change password form is external. This prevents access to the site
                    // until the password is correctly changed.
                    require_logout();
                } else {
                    // If we use the standard change password form, this user preference will be reset when the password
                    // is changed. Until then it will prevent access to the site.
                    set_user_preference('auth_forcepasswordchange', 1, $USER);
                }
                echo $OUTPUT->header();
                echo $OUTPUT->confirm(get_string('auth_passwordisexpired', 'auth'), $passwordchangeurl, $urltogo);
                echo $OUTPUT->footer();
                exit;
            }
        }

        // Discard any errors before the last redirect.
        unset($SESSION->loginerrormsg);
        unset($SESSION->logininfomsg);

        // Discard loginredirect if we are redirecting away.
        unset($SESSION->loginredirect);

        // test the session actually works by redirecting to self
        $SESSION->wantsurl = $urltogo;
        redirect(new moodle_url(get_login_url(), array('testsession'=>$USER->id)));

    } else {
        if (empty($errormsg)) {
            if ($errorcode == AUTH_LOGIN_UNAUTHORISED) {
                $errormsg = get_string("unauthorisedlogin", "", $frm->username);
            } else if ($errorcode == AUTH_LOGIN_FAILED_RECAPTCHA) {
                $errormsg = get_string('missingrecaptchachallengefield');
            } else {
                $errormsg = get_string("invalidlogin");
                $errorcode = 3;
            }
        }
    }
}

/// Detect problems with timedout sessions
if ($session_has_timed_out and !data_submitted()) {
    $errormsg = get_string('sessionerroruser', 'error');
    $errorcode = 4;
}

/// First, let's remember where the user was trying to get to before they got here

if (empty($SESSION->wantsurl)) {
    $SESSION->wantsurl = null;
    $referer = get_local_referer(false);
    if ($referer &&
            $referer != $CFG->wwwroot &&
            $referer != $CFG->wwwroot . '/' &&
            $referer != $CFG->wwwroot . '/login/' &&
            strpos($referer, $CFG->wwwroot . '/login/?') !== 0 &&
            strpos($referer, $CFG->wwwroot . '/login/index.php') !== 0) { // There might be some extra params such as ?lang=.
        $SESSION->wantsurl = $referer;
    }
}

// Check if loginredirect is set in the SESSION.
if ($errorcode && isset($SESSION->loginredirect)) {
    $loginredirect = $SESSION->loginredirect;
}
$SESSION->loginredirect = $loginredirect;

/// Redirect to alternative login URL if needed
if (!empty($CFG->alternateloginurl) && $loginredirect) {
    $loginurl = new moodle_url($CFG->alternateloginurl);

    $loginurlstr = $loginurl->out(false);

    if ($SESSION->wantsurl != '' && strpos($SESSION->wantsurl, $loginurlstr) === 0) {
        // We do not want to return to alternate url.
        $SESSION->wantsurl = null;
    }

    // If error code then add that to url.
    if ($errorcode) {
        $loginurl->param('errorcode', $errorcode);
    }

    redirect($loginurl->out(false));
}

/// Generate the login page with forms

if (!isset($frm) or !is_object($frm)) {
    $frm = new stdClass();
}

$authsequence = $authentication->get_enabled_plugins();

if (empty($frm->username) && $authsequence[0] != 'shibboleth') {  // See bug 5184
    if (!empty($_GET["username"])) {
        // we do not want data from _POST here
        $frm->username = clean_param($_GET["username"], PARAM_RAW); // we do not want data from _POST here
    } else {
        $frm->username = get_moodle_cookie();
    }

    $frm->password = "";
}

if (!empty($SESSION->loginerrormsg) || !empty($SESSION->logininfomsg)) {
    // We had some messages before redirect, show them now.
    $errormsg = $SESSION->loginerrormsg ?? '';
    $infomsg = $SESSION->logininfomsg ?? '';
    $errorcode = (int) ($SESSION->loginerrorcode ?? 0);
    unset($SESSION->loginerrormsg);
    unset($SESSION->logininfomsg);
    unset($SESSION->loginerrorcode);

} else if ($testsession) {
    // No need to redirect here.
    unset($SESSION->loginerrormsg);
    unset($SESSION->logininfomsg);

} else if ($errormsg or !empty($frm->password)) {
    // We must redirect after every password submission.
    if ($errormsg) {
        $SESSION->loginerrormsg = $errormsg;
        $SESSION->loginerrorcode = $errorcode;
    }

    // Add redirect param to url.
    $loginurl = new moodle_url('/login/index.php');
    $loginurl->param('loginredirect', $SESSION->loginredirect);

    redirect($loginurl->out(false));
}

$PAGE->set_title($loginsite);
$PAGE->set_heading("$site->fullname");

echo $OUTPUT->header();

if (isloggedin() and !isguestuser()) {
    // prevent logging when already logged in, we do not want them to relogin by accident because sesskey would be changed
    echo $OUTPUT->box_start();
    $logout = new single_button(new moodle_url('/login/logout.php', array('sesskey'=>sesskey(),'loginpage'=>1)), get_string('logout'), 'post');
    $continue = new single_button(new moodle_url('/'), get_string('gobacktosite'), 'get');
    echo $OUTPUT->confirm(
        message: get_string('alreadyloggedin', 'error', fullname($USER)),
        continue: $logout,
        cancel: $continue,
        displayoptions: ['confirmtitle' => get_string('logoutconfirmtitle')],
    );
    echo $OUTPUT->box_end();
} else {
    $loginform = new \core_auth\output\login($authsequence, $frm->username);
    $loginform->set_error($errormsg, $errorcode);
    $loginform->set_info($infomsg);
    echo $OUTPUT->render($loginform);
}

echo $OUTPUT->footer();
