<?php
/**
 * Tools → wecom מאגר ידע
 * Status, export of the live library, and import (used once to move the
 * content people created on the GitHub Pages version into WordPress).
 */

defined( 'ABSPATH' ) || exit;

class Wecom_KB_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wecom_kb_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_wecom_kb_import', array( __CLASS__, 'import' ) );
		add_action( 'admin_post_wecom_kb_ai_key', array( __CLASS__, 'save_ai_key' ) );
		add_action( 'admin_post_wecom_kb_guest', array( __CLASS__, 'save_guest' ) );
		add_action( 'admin_notices', array( __CLASS__, 'guest_notice' ) );
		add_action( 'admin_post_wecom_kb_roles', array( __CLASS__, 'save_roles' ) );
	}

	/** Saves the access level chosen for each role on the "הרשאות" screen. */
	public static function save_roles() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'אין הרשאה.', 403 );
		}
		check_admin_referer( 'wecom_kb_roles' );
		$posted = isset( $_POST['wecom_kb_role'] ) && is_array( $_POST['wecom_kb_role'] ) ? wp_unslash( $_POST['wecom_kb_role'] ) : array();
		$valid  = array_keys( wp_roles()->get_names() );
		$save   = array();
		foreach ( $posted as $role => $level ) {
			$role  = sanitize_key( $role );
			$level = sanitize_key( $level );
			if ( in_array( $role, $valid, true ) && in_array( $level, array( 'read', 'edit' ), true ) ) {
				$save[ $role ] = $level;
			}
		}
		update_option( WECOM_KB_ROLE_OPTION, $save, false );
		wp_safe_redirect( add_query_arg( 'wecom_kb_notice', 'roles_saved', admin_url( 'tools.php?page=wecom-kb' ) ) . '#wecom-kb-roles' );
		exit;
	}

	/** The "הרשאות" table: every site role, how many users have it, and its access. */
	private static function render_roles() {
		$counts = count_users();
		$counts = isset( $counts['avail_roles'] ) ? $counts['avail_roles'] : array();
		$names  = wp_roles()->get_names();
		?>
		<h2 id="wecom-kb-roles">הרשאות</h2>
		<p style="max-width:760px">כל משתמש מחובר רואה את כל התוכן שפורסם. כאן קובעים לכל תפקיד באתר אם הוא <strong>צפייה</strong> בלבד, או <strong>עריכה</strong>: יצירה, עריכה, אישור ופרסום של פריטי ידע וטיוטות. מנהלי האתר תמיד בעלי הרשאה מלאה, כולל ייבוא וייצוא. התפקידים עצמם והשיוך של משתמשים לתפקידים נשארים כפי שהם באתר.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wecom_kb_roles">
			<?php wp_nonce_field( 'wecom_kb_roles' ); ?>
			<table class="widefat striped" style="max-width:640px">
				<thead><tr><th>תפקיד</th><th>משתמשים</th><th>הרשאה במאגר הידע</th></tr></thead>
				<tbody>
				<?php foreach ( $names as $role => $label ) : ?>
					<?php
					$r     = get_role( $role );
					$admin = $r && $r->has_cap( 'manage_options' );
					$level = wecom_kb_role_access( $role );
					?>
					<tr>
						<td><?php echo esc_html( translate_user_role( $label ) ); ?> <code style="font-size:11px"><?php echo esc_html( $role ); ?></code></td>
						<td><?php echo (int) ( isset( $counts[ $role ] ) ? $counts[ $role ] : 0 ); ?></td>
						<td>
							<?php if ( $admin ) : ?>
								מלאה (מנהל אתר)
							<?php else : ?>
								<label style="margin-left:14px"><input type="radio" name="wecom_kb_role[<?php echo esc_attr( $role ); ?>]" value="read" <?php checked( 'read', $level ); ?>> צפייה</label>
								<label><input type="radio" name="wecom_kb_role[<?php echo esc_attr( $role ); ?>]" value="edit" <?php checked( 'edit', $level ); ?>> עריכה</label>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">משתמש עם כמה תפקידים מקבל עריכה אם אחד מהם מוגדר לעריכה. תפקיד חדש שעוד לא נשמר כאן מקבל עריכה רק אם הוא יכול לערוך פוסטים באתר.</p>
			<?php submit_button( 'שמירת הרשאות', 'primary', 'submit', false ); ?>
		</form>
		<?php
	}

	/** Switches the temporary bridge (read without signing in, internal network only) on or off. */
	public static function save_guest() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'אין הרשאה.', 403 );
		}
		check_admin_referer( 'wecom_kb_guest' );
		$on = isset( $_POST['wecom_kb_guest_on'] );
		update_option( WECOM_KB_GUEST_OPTION, $on ? 1 : 0 );
		wp_safe_redirect( add_query_arg( 'wecom_kb_notice', $on ? 'guest_on' : 'guest_off', admin_url( 'tools.php?page=wecom-kb' ) ) . '#wecom-kb-guest' );
		exit;
	}

	/** While the bridge is on, every administrator sees a reminder to switch it off later. */
	public static function guest_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( WECOM_KB_GUEST_OPTION ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>מאגר הידע פתוח לקריאה ללא התחברות מהרשת הפנימית.</strong> זו גישה זמנית. כשההתחברות עם Microsoft חוזרת לעבוד, יש לכבות אותה ב<a href="' . esc_url( admin_url( 'tools.php?page=wecom-kb#wecom-kb-guest' ) ) . '">הגדרות מאגר הידע</a>.</p></div>';
	}

	private static function render_guest() {
		$on = (bool) get_option( WECOM_KB_GUEST_OPTION );
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		?>
		<h2 id="wecom-kb-guest">גישה זמנית מהרשת הפנימית</h2>
		<p style="max-width:760px">כשההתחברות עם Microsoft לא עובדת, אפשר לפתוח את מאגר הידע לקריאה <strong>בלי התחברות</strong>, רק למי שגולש מהרשת הפנימית (משרד או VPN). המבקרים רואים רק פריטים שפורסמו, בלי עריכה ובלי היסטוריית גרסאות. משתמשים מחוברים ממשיכים לעבוד כרגיל.
			<br><strong>לתשומת לב:</strong> בזמן שהגישה פתוחה אין תיעוד של מי קרא מה, וכל מי שמחובר לרשת הפנימית יכול לקרוא. כבו אותה ברגע שההתחברות חוזרת לעבוד.</p>
		<p>טווחי כתובות מותרים: <code dir="ltr"><?php echo esc_html( implode( ', ', wecom_kb_guest_ranges() ) ); ?></code>
			· הכתובת שלכם עכשיו: <code dir="ltr"><?php echo esc_html( $ip ); ?></code> (<?php echo wecom_kb_client_is_internal() ? 'ברשת הפנימית' : 'מחוץ לטווחים'; ?>)</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wecom_kb_guest">
			<?php wp_nonce_field( 'wecom_kb_guest' ); ?>
			<label><input type="checkbox" name="wecom_kb_guest_on" value="1" <?php checked( $on ); ?>> פתיחת מאגר הידע לקריאה ללא התחברות מהרשת הפנימית</label>
			<p><?php submit_button( 'שמירה', 'primary', 'submit', false ); ?>
				<?php if ( $on ) : ?><span style="color:#b32d2e;margin-right:10px">● פתוח עכשיו</span><?php else : ?><span style="color:#50575e;margin-right:10px">○ סגור (כל המשתמשים מתחברים)</span><?php endif; ?></p>
		</form>
		<?php
	}

	public static function save_ai_key() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'אין הרשאה.', 403 );
		}
		check_admin_referer( 'wecom_kb_ai_key' );
		$key = isset( $_POST['wecom_kb_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wecom_kb_key'] ) ) ) : '';
		if ( isset( $_POST['remove'] ) ) {
			delete_option( Wecom_KB_Importer::OPTION_KEY );
		} elseif ( '' !== $key ) {
			update_option( Wecom_KB_Importer::OPTION_KEY, $key, false ); // not autoloaded
		}
		wp_safe_redirect( add_query_arg( 'wecom_kb_notice', 'ai_saved', admin_url( 'tools.php?page=wecom-kb' ) ) );
		exit;
	}

	public static function menu() {
		add_management_page( 'wecom מאגר ידע', 'wecom מאגר ידע', 'manage_options', 'wecom-kb', array( __CLASS__, 'render' ) );
	}

	/**
	 * Paste into the browser console on the old GitHub Pages site to
	 * download everything that browser has saved.
	 */
	private static function console_snippet() {
		return "(function(){var g=function(k){try{return JSON.parse(localStorage.getItem(k))}catch(e){return null}};"
			. "var d={topics:g('wecom_kb_topics_v1'),docs:g('wecom_kb_docs_v1')||{},trash:g('wecom_kb_trash_v1')||[],seedVersion:+(localStorage.getItem('wecom_kb_seed_version_v1')||0)};"
			. "if(!d.topics){alert('לא נמצאו נתונים שמורים בדפדפן הזה');return;}"
			. "var a=document.createElement('a');a.href=URL.createObjectURL(new Blob([JSON.stringify(d)],{type:'application/json'}));"
			. "a.download='wecom-kb-export.json';a.click();})();";
	}

	public static function render() {
		$page_id = (int) get_option( 'wecom_kb_page_id' );
		$current = Wecom_KB_Store::current();
		$latest  = $current ? Wecom_KB_Store::history_item( $current['id'] ) : null;
		$notice  = isset( $_GET['wecom_kb_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['wecom_kb_notice'] ) ) : '';
		?>
		<div class="wrap" dir="rtl">
			<h1>wecom – מאגר ידע פנימי</h1>

			<?php if ( 'imported' === $notice ) : ?>
				<div class="notice notice-success"><p>הייבוא הושלם. הגרסה הקודמת נשמרה בהיסטוריית הגרסאות.</p></div>
			<?php elseif ( 'ai_saved' === $notice ) : ?>
				<div class="notice notice-success"><p>הגדרות המרת המסמכים נשמרו.</p></div>
			<?php elseif ( 'roles_saved' === $notice ) : ?>
				<div class="notice notice-success"><p>ההרשאות נשמרו. הן חלות מהכניסה הבאה של כל משתמש לאפליקציה.</p></div>
			<?php elseif ( 'guest_on' === $notice ) : ?>
				<div class="notice notice-success"><p>מאגר הידע פתוח עכשיו לקריאה ללא התחברות מהרשת הפנימית.</p></div>
			<?php elseif ( 'guest_off' === $notice ) : ?>
				<div class="notice notice-success"><p>הגישה הזמנית נסגרה. כל המשתמשים מתחברים כרגיל.</p></div>
			<?php elseif ( $notice ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<h2>סטטוס</h2>
			<table class="widefat striped" style="max-width:640px">
				<tr>
					<th>עמוד האפליקציה</th>
					<td>
						<?php if ( $page_id && get_post( $page_id ) ) : ?>
							<a href="<?php echo esc_url( get_permalink( $page_id ) ); ?>" target="_blank"><?php echo esc_html( get_permalink( $page_id ) ); ?></a>
						<?php else : ?>
							לא הוגדר. צרו עמוד ובחרו בתבנית "wecom – מאגר ידע (מסך מלא)".
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th>גרסאות שמורות</th>
					<td><?php echo (int) Wecom_KB_Store::count(); ?></td>
				</tr>
				<tr>
					<th>שמירה אחרונה</th>
					<td>
						<?php
						if ( $latest ) {
							echo esc_html( wp_date( 'd/m/Y H:i', (int) ( $latest['ts'] / 1000 ) ) . ' · ' . $latest['author'] . ' · ' . $latest['label'] );
						} else {
							echo 'עדיין אין נתונים. התוכן ההתחלתי ייטען בכניסה הראשונה של עורך לאפליקציה.';
						}
						?>
					</td>
				</tr>
			</table>

			<?php self::render_roles(); ?>

			<?php self::render_guest(); ?>

			<h2>המרת מסמכי מקור (AI)</h2>
			<p style="max-width:760px">עורכים יכולים להעלות מסמך מקור (PDF, Word או טקסט) והמערכת ממירה אותו לטיוטת פריט ידע במבנה המתאים. הטיוטה לא מתפרסמת אוטומטית: עורך בודק ומאשר אותה.
				<br><strong>לתשומת לב:</strong> תוכן המסמך נשלח לשירות של Anthropic לצורך ההמרה. ודאו שמדיניות החברה מאפשרת זאת. העלות היא בערך כמה סנטים עד עשרות סנטים למסמך.</p>
			<?php if ( defined( 'WECOM_KB_ANTHROPIC_KEY' ) && WECOM_KB_ANTHROPIC_KEY ) : ?>
				<p>✅ מפתח API מוגדר בקובץ <code>wp-config.php</code> (WECOM_KB_ANTHROPIC_KEY).</p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wecom_kb_ai_key">
					<?php wp_nonce_field( 'wecom_kb_ai_key' ); ?>
					<p>
						<?php if ( Wecom_KB_Importer::enabled() ) : ?>
							✅ מוגדר מפתח API שמסתיים ב-<code><?php echo esc_html( substr( Wecom_KB_Importer::api_key(), -4 ) ); ?></code>.
						<?php else : ?>
							המרת מסמכים כבויה — אין מפתח API.
						<?php endif; ?>
					</p>
					<input type="password" name="wecom_kb_key" autocomplete="off" placeholder="sk-ant-..." style="width:360px;direction:ltr">
					<?php submit_button( Wecom_KB_Importer::enabled() ? 'החלף מפתח' : 'שמור מפתח', 'primary', 'submit', false ); ?>
					<?php if ( Wecom_KB_Importer::enabled() ) : ?>
						<?php submit_button( 'הסר מפתח', 'delete', 'remove', false ); ?>
					<?php endif; ?>
					<p class="description">מפתח נוצר בכתובת console.anthropic.com. לאבטחה מוגברת אפשר להגדיר אותו בקובץ wp-config.php: <code>define( 'WECOM_KB_ANTHROPIC_KEY', '...' );</code></p>
				</form>
			<?php endif; ?>

			<h2>ייצוא</h2>
			<p>הורדת הספרייה הנוכחית כקובץ JSON (גיבוי).</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wecom_kb_export">
				<?php wp_nonce_field( 'wecom_kb_export' ); ?>
				<?php submit_button( 'הורדת קובץ JSON', 'secondary', 'submit', false ); ?>
			</form>

			<h2>ייבוא</h2>
			<p>מחליף את הספרייה הנוכחית בתוכן הקובץ. הגרסה הנוכחית לא נמחקת, אלא נשמרת בהיסטוריה וניתן לשחזר אותה מתוך האפליקציה.</p>
			<details style="margin-bottom:12px;max-width:760px">
				<summary><strong>איך מוציאים את התוכן מהגרסה הישנה (GitHub Pages)?</strong></summary>
				<ol>
					<li>פתחו את האתר הישן בדפדפן שבו נוצר התוכן (הנתונים שמורים רק בדפדפן הזה).</li>
					<li>לחצו F12 ועברו ללשונית Console.</li>
					<li>הדביקו את השורה הבאה ולחצו Enter. יירד קובץ בשם <code>wecom-kb-export.json</code>.</li>
				</ol>
				<textarea readonly rows="5" style="width:100%;direction:ltr;font-family:monospace;font-size:12px" onclick="this.select()"><?php echo esc_textarea( self::console_snippet() ); ?></textarea>
			</details>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wecom_kb_import">
				<?php wp_nonce_field( 'wecom_kb_import' ); ?>
				<input type="file" name="wecom_kb_file" accept=".json,application/json" required>
				<?php submit_button( 'ייבוא', 'primary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	public static function export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'אין הרשאה.', 403 );
		}
		check_admin_referer( 'wecom_kb_export' );

		$current = Wecom_KB_Store::current();
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wecom-kb-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $current ? $current['data'] : new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		exit;
	}

	public static function import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'אין הרשאה.', 403 );
		}
		check_admin_referer( 'wecom_kb_import' );

		$back = admin_url( 'tools.php?page=wecom-kb' );
		$fail = function ( $msg ) use ( $back ) {
			wp_safe_redirect( add_query_arg( 'wecom_kb_notice', rawurlencode( $msg ), $back ) );
			exit;
		};

		if ( empty( $_FILES['wecom_kb_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['wecom_kb_file']['tmp_name'] ) ) {
			$fail( 'לא התקבל קובץ.' );
		}

		$state = json_decode( file_get_contents( $_FILES['wecom_kb_file']['tmp_name'] ) );
		if ( null === $state ) {
			$fail( 'הקובץ אינו JSON תקין.' );
		}

		$sanitizer = new Wecom_KB_Sanitizer();
		$state     = $sanitizer->library( $state );
		if ( is_wp_error( $state ) ) {
			$fail( $state->get_error_message() );
		}

		$id = Wecom_KB_Store::save( $state, 'ייבוא מקובץ', 0, true );
		if ( is_wp_error( $id ) ) {
			$fail( $id->get_error_message() );
		}

		wp_safe_redirect( add_query_arg( 'wecom_kb_notice', 'imported', $back ) );
		exit;
	}
}
