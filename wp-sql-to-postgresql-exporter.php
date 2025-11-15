<?php
/**
 * Plugin Name: WP Table JSON Exporter (paged + keyset + robust progress)
 * Description: Export selected WP DB tables to JSON/NDJSON with per-table progress (rows, rate, ETA). Paged AJAX with keyset pagination to avoid timeouts; optional PHP-serialized decoding.
 * Version: 2.5.0
 * Author: Your Team
 */

if ( ! defined('ABSPATH') ) exit;

class WP_Table_JSON_Exporter_AJAX {
    const PREFERRED_CAP = 'export';       // fall back to manage_options if not present
    private $prefix_only = true;          // list only $wpdb->prefix% tables

    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        // Paged endpoints
        add_action('wp_ajax_wtje_export_init',  [$this, 'ajax_export_init']);
        add_action('wp_ajax_wtje_export_step',  [$this, 'ajax_export_step']);

        // (Optional) single-shot endpoint (unused by UI)
        add_action('wp_ajax_wtje_export_table', [$this, 'ajax_export_table']);

        // housekeeping: prune export dirs older than 24h
        add_action('admin_init', [$this, 'maybe_cleanup_old_exports']);
    }

    /** Admin page */
    public function menu() {
        add_management_page(
            'Table JSON Export',
            'Table JSON Export',
            $this->capability(),
            'wp-table-json-exporter',
            [$this, 'render_page']
        );
    }

    private function capability() {
        return current_user_can(self::PREFERRED_CAP) ? self::PREFERRED_CAP : 'manage_options';
    }

    public function enqueue_assets($hook) {
        if ($hook !== 'tools_page_wp-table-json-exporter') return;
        wp_register_script('wtje-admin', false, [], null, true);
        wp_add_inline_script('wtje-admin', '/* placeholder to satisfy handle */', 'after');
        wp_enqueue_script('wtje-admin');
        // tiny CSS for progress rows
        echo '<style>
          .wtje-row{display:flex;align-items:center;gap:10px;padding:6px 8px;border:1px solid #e2e8f0;border-radius:6px;margin:6px 0;}
          .wtje-row.done{background:#f0fff4;border-color:#c6f6d5}
          .wtje-row.error{background:#fff5f5;border-color:#fed7d7}
          .wtje-title{min-width:260px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
          .wtje-bar{flex:1;height:12px;background:#edf2f7;border-radius:999px;overflow:hidden}
          .wtje-fill{height:100%;width:0;background:#2271b1;transition:width .15s ease}
          .wtje-stats{font-size:12px;color:#4a5568;min-width:230px;text-align:right}
          .wtje-badge{display:inline-block;padding:2px 6px;border-radius:4px;font-size:11px;background:#e2e8f0;color:#1a202c}
          .wtje-badge.ok{background:#c6f6d5;color:#22543d}
          .wtje-badge.err{background:#fed7d7;color:#742a2a}
        </style>';
    }

    /** Render admin UI */
    public function render_page() {
        if ( ! current_user_can( $this->capability() ) ) {
            wp_die('Insufficient permissions.');
        }
        global $wpdb;
        $like   = $this->prefix_only ? $wpdb->esc_like($wpdb->prefix) . '%' : '%';
        $tables = $wpdb->get_col( $wpdb->prepare("SHOW TABLES LIKE %s", $like) );
        $nonce  = wp_create_nonce('wtje_export');
        $session = 's'.wp_generate_password(10,false);
        ?>
        <div class="wrap">
            <h1>Table JSON Export</h1>
            <p>Select tables and click <strong>Start export</strong>. Each table downloads when finished. You’ll see progress, speed, and ETA for each.</p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Tables</th>
                    <td>
                        <label><input type="checkbox" id="wtje_select_all" /> <strong>Select all</strong></label>
                        <div id="wtje_table_list" style="max-height: 320px; overflow: auto; border: 1px solid #ccd0d4; padding: 8px; margin-top: 8px;">
                            <?php foreach ( $tables as $t ): ?>
                                <label style="display:block; margin:2px 0;">
                                    <input type="checkbox" class="wtje_table" value="<?php echo esc_attr($t); ?>">
                                    <code><?php echo esc_html($t); ?></code>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="description">Only tables matching <code><?php echo esc_html($like); ?></code> are listed.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="wtje_format">Per-file format</label></th>
                    <td>
                        <select id="wtje_format">
                            <option value="ndjson" selected>NDJSON (one row per line)</option>
                            <option value="json">JSON array</option>
                        </select>
                        <p class="description">NDJSON is recommended for PostgreSQL imports and streaming.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">Decode serialized values</th>
                    <td>
                        <label><input type="checkbox" id="wtje_decode" checked> Use <code>maybe_unserialize()</code> on each column</label>
                        <p class="description">Great for options/meta where values are PHP-serialized.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">Chunk size</th>
                    <td>
                        <input type="number" id="wtje_chunk" value="2000" min="100" step="100" />
                        <p class="description">Rows per request. If you see 502/504s, set 500–1000.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">Column filter (optional)</th>
                    <td>
                        <input type="text" id="wtje_columns" placeholder="e.g. ID, post_id, meta_key, meta_value" style="width: 420px;" />
                        <p class="description">Comma-separated. Leave empty to export all columns.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">WHERE (optional)</th>
                    <td>
                        <input type="text" id="wtje_where" placeholder="e.g. post_type = 'post' AND post_status = 'publish'" style="width: 520px;" />
                        <p class="description">Raw SQL WHERE (without <code>WHERE</code>). No semicolons.</p>
                    </td>
                </tr>
            </table>

            <p>
                <button id="wtje_start" class="button button-primary">Start export</button>
                <span id="wtje_status" style="margin-left:10px;"></span>
            </p>

            <div id="wtje_progress_wrap" style="display:none; margin-top:10px;">
                <div id="wtje_rows"></div>
                <ul id="wtje_log" style="margin-top:12px; max-height:240px; overflow:auto; border:1px solid #ddd; padding:8px;"></ul>
            </div>
        </div>

        <script>
        (function(){
          const $ = (sel)=>document.querySelector(sel);
          const $$= (sel)=>Array.from(document.querySelectorAll(sel));
          const selectAll = $('#wtje_select_all');
          const startBtn  = $('#wtje_start');
          const statusEl  = $('#wtje_status');
          const progWrap  = $('#wtje_progress_wrap');
          const rowsWrap  = $('#wtje_rows');
          const logEl     = $('#wtje_log');

          if (selectAll) selectAll.addEventListener('change', ()=> $$('.wtje_table').forEach(cb => cb.checked = selectAll.checked));

          function log(msg, cls){
            const li = document.createElement('li');
            li.textContent = msg;
            if (cls) li.className = cls;
            logEl.appendChild(li); logEl.scrollTop = logEl.scrollHeight;
          }

          function makeRow(table){
            const row = document.createElement('div');
            row.className = 'wtje-row';
            row.innerHTML = `
              <div class="wtje-title"><span class="wtje-badge">waiting</span> <code>${table}</code></div>
              <div class="wtje-bar"><div class="wtje-fill"></div></div>
              <div class="wtje-stats">0 / ? rows • 0.0 r/s • ETA --:--</div>
            `;
            rowsWrap.appendChild(row);
            return {
              el: row,
              badge: row.querySelector('.wtje-badge'),
              fill: row.querySelector('.wtje-fill'),
              stats: row.querySelector('.wtje-stats'),
              setStatus(txt, type){
                this.badge.textContent = txt;
                this.badge.className = 'wtje-badge' + (type ? ' '+type : '');
              },
              setProgress(done, total, rate, eta){
                const pct = total ? Math.min(100, Math.round((done/total)*100)) : 0;
                this.fill.style.width = pct + '%';
                const etaTxt = (eta===Infinity || isNaN(eta)) ? '--:--' : new Date(eta*1000).toISOString().substr(14,5);
                this.stats.textContent = `${done.toLocaleString()} / ${total?total.toLocaleString():'?'} rows • ${rate.toFixed(1)} r/s • ETA ${etaTxt}`;
              },
              complete(){
                this.setStatus('done','ok');
                this.el.classList.add('done');
                this.setProgress(1,1,0,0);
              },
              error(){
                this.setStatus('error','err');
                this.el.classList.add('error');
              }
            };
          }

          function triggerDownload(url, filename) {
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            a.remove();
          }

          async function api(action, payload){
            const params = new URLSearchParams({ action, _ajax_nonce: '<?php echo esc_js($nonce); ?>', ...payload });
            const res = await fetch(ajaxurl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'}, body: params.toString() });
            if (!res.ok) throw new Error(action+' HTTP '+res.status);
            const j = await res.json();
            if (!j.success) throw new Error(j.message || (j.data && j.data.message) || action+' failed');
            return j.data;
          }

          // Retry wrapper with exponential backoff + adaptive chunking (client hint)
          async function withRetry(fn, {retries=4, baseDelay=400, onBackoff}={}){
            let attempt = 0;
            while (true) {
              try { return await fn(); }
              catch (e) {
                if (attempt >= retries) throw e;
                const delay = baseDelay * Math.pow(2, attempt);
                if (onBackoff) onBackoff(attempt+1, delay, e);
                await new Promise(r=>setTimeout(r, delay));
                attempt++;
              }
            }
          }

          async function pagedExport(table, params, ui){
            ui.setStatus('counting…');
            const init = await withRetry(()=>api('wtje_export_init', {
              session: params.session,
              table,
              format: params.format,
              decode: params.decode ? '1' : '',
              chunk: String(params.chunk),
              columns: params.columns,
              where: params.where
            }));
            const total = init.total_rows;
            let lastTs = Date.now();
            let lastRows = 0;
            let currentChunk = params.chunk;

            ui.setStatus('exporting');

            while (true) {
              const stepFn = ()=>api('wtje_export_step', { token: init.token });
              const step = await withRetry(stepFn, {
                onBackoff: (n, ms, err)=>{
                  // If we’re backing off (e.g., 502), suggest smaller chunk for next step
                  if (currentChunk > 200) currentChunk = Math.max(200, Math.floor(currentChunk/2));
                  ui.setStatus(`retry ${n}…`);
                }
              });
              const now = Date.now();
              const doneRows = step.rows;
              const dt = Math.max(1, (now - lastTs)/1000);
              const rate = (doneRows - lastRows)/dt;
              const remain = (total && rate>0) ? (total - doneRows)/rate : Infinity;
              ui.setProgress(doneRows, total, isFinite(rate)?rate:0, remain);
              lastTs = now; lastRows = doneRows;

              if (step.done) {
                ui.complete();
                triggerDownload(step.file_url, step.file_name);
                return { rows: doneRows, file_url: step.file_url, file_name: step.file_name };
              }
              await new Promise(r=>setTimeout(r, 60));
            }
          }

          $('#wtje_progress_wrap').style.display = 'block';

          startBtn.addEventListener('click', async ()=>{
            const tables = $$('.wtje_table').filter(cb=>cb.checked).map(cb=>cb.value);
            if (!tables.length) { alert('Please select at least one table.'); return; }
            const format  = $('#wtje_format').value;
            const decode  = $('#wtje_decode').checked;
            const chunk   = parseInt($('#wtje_chunk').value || '2000', 10);
            const columns = $('#wtje_columns').value || '';
            const where   = $('#wtje_where').value || '';

            statusEl.textContent = 'Running…';
            rowsWrap.innerHTML = '';
            logEl.innerHTML = '';
            startBtn.disabled = true;
            $('#wtje_table_list').style.pointerEvents = 'none';

            try {
              for (let i=0;i<tables.length;i++) {
                const tbl = tables[i];
                const ui = makeRow(tbl);
                log(`Starting ${tbl}…`);
                try {
                  const result = await pagedExport(tbl, { session: '<?php echo esc_js($session); ?>', format, decode, chunk, columns, where }, ui);
                  log(`✓ ${tbl} — ${result.rows.toLocaleString()} rows → ${result.file_name}`);
                } catch (e) {
                  ui.error();
                  log(`✗ ${tbl} — ${e.message}`, 'err');
                }
              }
              statusEl.textContent = 'Finished.';
            } finally {
              startBtn.disabled = false;
              $('#wtje_table_list').style.pointerEvents = 'auto';
            }
          });
        })();
        </script>
        <?php
    }

    /* -------------------------
       Paged export: init + step
    --------------------------*/

    /** Detect primary key column name (or null) */
    private function get_pk_column($table) {
        global $wpdb;
        $pk = $wpdb->get_row($wpdb->prepare("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'"));
        if ($pk && !empty($pk->Column_name)) return $pk->Column_name;
        // Sensible fallbacks common in WP tables
        foreach (['ID','id','meta_id','option_id','comment_ID','term_id','umeta_id','user_id','link_id','activity_id','activity_meta_id'] as $guess) {
            $has = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `$table` LIKE %s", $guess));
            if ($has) return $guess;
        }
        return null;
    }

    public function ajax_export_init() {
        if ( ! current_user_can( $this->capability() ) ) wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        check_ajax_referer('wtje_export');
        @ini_set('max_execution_time','0'); @set_time_limit(0);

        global $wpdb;
        $table   = isset($_POST['table'])   ? sanitize_text_field($_POST['table']) : '';
        $format  = isset($_POST['format'])  ? sanitize_text_field($_POST['format']) : 'ndjson';
        $decode  = ! empty($_POST['decode']);
        $columns = isset($_POST['columns']) ? sanitize_text_field($_POST['columns']) : '';
        $where   = isset($_POST['where'])   ? trim($_POST['where']) : '';
        $chunk   = max(100, intval($_POST['chunk'] ?? 2000));
        $session = isset($_POST['session']) ? sanitize_text_field($_POST['session']) : ('s'.wp_generate_password(8,false));

        // whitelist table
        $like = $this->prefix_only ? $wpdb->esc_like($wpdb->prefix) . '%' : '%';
        $all  = $wpdb->get_col( $wpdb->prepare("SHOW TABLES LIKE %s", $like) );
        if ( ! in_array($table, $all, true) ) wp_send_json_error(['message'=>'Invalid table.'], 400);
        if ($where && strpos($where,';') !== false) wp_send_json_error(['message'=>'Semicolons not allowed.'], 400);

        // columns
        $all_cols = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`");
        if (empty($all_cols)) wp_send_json_error(['message'=>'Could not read columns.'], 500);
        if ($columns) {
            $req = array_values(array_filter(array_map('trim', explode(',', $columns))));
            $cols = array_values(array_intersect($all_cols, $req));
            if (empty($cols)) wp_send_json_error(['message'=>'No valid columns after filtering.'], 400);
        } else {
            $cols = $all_cols;
        }
        $quoted_cols = array_map(fn($c)=>'`'.str_replace('`','``',$c).'`', $cols);
        $col_sql = implode(', ', $quoted_cols);
        $base_sql = "FROM `{$table}`" . ($where ? " WHERE {$where}" : '');

        // total rows for progress
        $total_rows = (int) $wpdb->get_var("SELECT COUNT(*) {$base_sql}");

        // detect PK for keyset
        $pk = $this->get_pk_column($table);
        $has_pk = $pk !== null;

        // prepare session dir + empty file (group tables by session)
        $upload = wp_upload_dir(null, false);
        $root = trailingslashit($upload['basedir']) . 'wtje_exports';
        $session_dir = $root . '/' . sanitize_file_name($session);
        if (!is_dir($session_dir)) {
            if (!wp_mkdir_p($session_dir)) wp_send_json_error(['message'=>'Failed to create export dir.'], 500);
        }
        $safe_base = sanitize_file_name($table);
        $ext = ($format === 'ndjson') ? 'ndjson' : 'json';
        $file_path = "{$session_dir}/{$safe_base}.{$ext}";
        $fh = @fopen($file_path, 'wb');
        if (!$fh) wp_send_json_error(['message'=>'Failed to open export file.'], 500);
        if ($format === 'json') fwrite($fh, "["); // start array
        fclose($fh);

        // save state
        $token = 'wtje_'.wp_generate_password(12,false);
        $state = [
            'table'=>$table, 'format'=>$format, 'decode'=>$decode, 'chunk'=>$chunk,
            'col_sql'=>$col_sql, 'base_sql'=>$base_sql,
            'file_path'=>$file_path,
            'file_url'=> trailingslashit($upload['baseurl']).'wtje_exports/'.basename($session_dir).'/'.basename($file_path),
            'rows'=>0, 'first_json'=>true, 'total_rows'=>$total_rows,
            'pk'=>$pk, 'last_pk'=>null, 'offset'=>0 // offset kept for fallback
        ];
        set_transient($token, $state, HOUR_IN_SECONDS);

        wp_send_json_success([
            'token'=>$token,
            'file_url'=> trailingslashit($upload['baseurl']).'wtje_exports/'.basename($session_dir).'/'.basename($file_path),
            'file_name'=>basename($file_path),
            'total_rows'=>$total_rows
        ]);
    }

    public function ajax_export_step() {
        if ( ! current_user_can( $this->capability() ) ) wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        check_ajax_referer('wtje_export');
        @ini_set('max_execution_time','0'); @set_time_limit(0);

        global $wpdb;
        $token = isset($_POST['token']) ? sanitize_text_field($_POST['token']) : '';
        $state = $token ? get_transient($token) : null;
        if (!$state) wp_send_json_error(['message'=>'Export session not found/expired.'], 400);

        $chunk   = intval($state['chunk']);
        $decode  = !empty($state['decode']);
        $col_sql = $state['col_sql'];
        $base_sql= $state['base_sql'];
        $pk      = $state['pk'];
        $last_pk = $state['last_pk'];

        // Build SELECT using keyset if PK exists
        if ($pk) {
            $order = " ORDER BY `{$pk}` ASC";
            if ($last_pk === null) {
                $sql = "SELECT {$col_sql} {$base_sql}{$order} LIMIT %d";
                $rows = $wpdb->get_results( $wpdb->prepare($sql, $chunk), ARRAY_A );
            } else {
                // append AND or WHERE depending on base_sql
                $sql = "SELECT {$col_sql} {$base_sql}" . ( stripos($base_sql,' where ') !== false ? " AND" : " WHERE" ) . " `{$pk}` > %s{$order} LIMIT %d";
                $rows = $wpdb->get_results( $wpdb->prepare($sql, $last_pk, $chunk), ARRAY_A );
            }
        } else {
            // Fallback: OFFSET (slower on very large tables)
            $sql  = "SELECT {$col_sql} {$base_sql} LIMIT %d OFFSET %d";
            $rows = $wpdb->get_results( $wpdb->prepare($sql, $chunk, intval($state['offset'])), ARRAY_A );
        }

        $fh = @fopen($state['file_path'], 'ab');
        if (!$fh) wp_send_json_error(['message'=>'Cannot reopen export file.'], 500);

        $written = 0;
        if ($state['format'] === 'ndjson') {
            foreach ($rows as $row) {
                if ($decode) foreach ($row as $k=>$v) { $row[$k] = maybe_unserialize($v); }
                fwrite($fh, wp_json_encode($row, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
                $written++;
                if ($pk) $last_pk = $row[$pk];
            }
        } else { // JSON array
            foreach ($rows as $row) {
                if ($decode) foreach ($row as $k=>$v) { $row[$k] = maybe_unserialize($v); }
                if ($state['first_json']) { $state['first_json'] = false; }
                else { fwrite($fh, ","); }
                fwrite($fh, wp_json_encode($row, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
                $written++;
                if ($pk) $last_pk = $row[$pk];
            }
        }
        fclose($fh);

        if ($pk) {
            $state['last_pk'] = $last_pk;
        } else {
            $state['offset'] = intval($state['offset']) + $chunk;
        }
        $state['rows'] += $written;

        $done = ($written === 0); // no more rows
        if ($done && $state['format'] === 'json') {
            // close array
            $fh2 = @fopen($state['file_path'], 'ab'); if ($fh2) { fwrite($fh2, "]"); fclose($fh2); }
        }

        if ($done) {
            delete_transient($token);
            wp_send_json_success([
                'done'=>true,
                'rows'=>$state['rows'],
                'total_rows'=>$state['total_rows'],
                'file_url'=>$state['file_url'],
                'file_name'=>basename($state['file_path'])
            ]);
        } else {
            set_transient($token, $state, HOUR_IN_SECONDS);
            wp_send_json_success([
                'done'=>false,
                'rows'=>$state['rows'],
                'total_rows'=>$state['total_rows']
            ]);
        }
    }

    /* -------------------------------------
       Optional single-shot endpoint (unused)
    --------------------------------------*/
    public function ajax_export_table() {
        if ( ! current_user_can( $this->capability() ) ) wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        check_ajax_referer('wtje_export');

        // Lift limits
        @ini_set('max_execution_time', '0'); @set_time_limit(0); @ini_set('memory_limit', '512M');
        ignore_user_abort(true);
        if (function_exists('apache_setenv')) { @apache_setenv('no-gzip', '1'); }
        @ini_set('zlib.output_compression', '0');

        global $wpdb;

        $table   = isset($_POST['table'])   ? sanitize_text_field($_POST['table']) : '';
        $format  = isset($_POST['format'])  ? sanitize_text_field($_POST['format']) : 'ndjson';
        $decode  = ! empty($_POST['decode']);
        $chunk   = max(100, intval($_POST['chunk'] ?? 2000));
        $columns = isset($_POST['columns']) ? sanitize_text_field($_POST['columns']) : '';
        $where   = isset($_POST['where'])   ? trim($_POST['where']) : '';

        if (!$table) wp_send_json_error(['message' => 'No table provided.'], 400);

        $like   = $this->prefix_only ? $wpdb->esc_like($wpdb->prefix) . '%' : '%';
        $all    = $wpdb->get_col( $wpdb->prepare("SHOW TABLES LIKE %s", $like) );
        if ( ! in_array( $table, $all, true ) ) wp_send_json_error(['message' => 'Invalid table.'], 400);
        if ($where && strpos($where, ';') !== false) wp_send_json_error(['message' => 'Semicolons not allowed in WHERE.'], 400);

        $all_cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
        if (empty($all_cols)) wp_send_json_error(['message' => 'Could not read columns.'], 500);

        if ($columns) {
            $requested = array_map('trim', explode(',', $columns));
            $requested = array_filter($requested, fn($c)=>$c!=='');
            $cols = array_values(array_intersect($all_cols, $requested));
            if (empty($cols)) wp_send_json_error(['message' => 'No valid columns after filtering.'], 400);
        } else {
            $cols = $all_cols;
        }

        $quoted_cols = array_map(function($c){ return '`' . str_replace('`','``',$c) . '`'; }, $cols);
        $col_sql  = implode(', ', $quoted_cols);
        $base_sql = "FROM `{$table}`" . ( $where ? " WHERE {$where}" : '' );

        $upload = wp_upload_dir(null, false);
        $session_dir = trailingslashit($upload['basedir']) . 'wtje_exports/' . date('Ymd-His');
        if (!wp_mkdir_p($session_dir)) wp_send_json_error(['message' => 'Failed to create export directory.'], 500);
        $safe_base = sanitize_file_name($table);
        $ext       = ($format === 'ndjson') ? 'ndjson' : 'json';
        $file_path = "{$session_dir}/{$safe_base}.{$ext}";
        $fh = @fopen($file_path, 'wb');
        if (!$fh) wp_send_json_error(['message' => 'Failed to open export file for writing.'], 500);

        $rows_written = 0;
        try {
            $rows_written = $this->stream_ndjson_to_file($fh, $col_sql, $base_sql, $chunk, $decode);
            if ($format === 'json') { fseek($fh, 0); } // placeholder
        } finally {
            fclose($fh);
        }

        $session_url = trailingslashit($upload['baseurl']) . 'wtje_exports/' . basename($session_dir);
        $file_url = "{$session_url}/" . basename($file_path);

        wp_send_json_success([
            'file_url'  => esc_url_raw($file_url),
            'file_name' => basename($file_path),
            'rows'      => $rows_written,
        ]);
    }

    /** Write NDJSON to a file handle; returns number of rows (used by single-shot) */
    private function stream_ndjson_to_file($fh, $col_sql, $base_sql, $chunk, $decode) {
        global $wpdb;
        $offset = 0; $count = 0;
        while (true) {
            $sql  = "SELECT {$col_sql} {$base_sql} LIMIT %d OFFSET %d";
            $rows = $wpdb->get_results( $wpdb->prepare($sql, $chunk, $offset), ARRAY_A );
            if (empty($rows)) break;
            foreach ($rows as $row) {
                if ($decode) foreach ($row as $k => $v) { $row[$k] = maybe_unserialize($v); }
                fwrite($fh, wp_json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                $count++;
            }
            $offset += $chunk;
        }
        return $count;
    }

    /** Cleanup export dirs older than 24h */
    public function maybe_cleanup_old_exports() {
        $upload = wp_upload_dir(null, false);
        $root = trailingslashit($upload['basedir']) . 'wtje_exports';
        if (!is_dir($root)) return;
        $now = time();
        foreach (scandir($root) as $d) {
            if ($d === '.' || $d === '..') continue;
            $p = $root . '/' . $d;
            if (!is_dir($p)) continue;
            if ($now - @filemtime($p) > 86400) {
                $this->rrmdir($p);
            }
        }
    }

    private function rrmdir($dir) {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = $dir . '/' . $f;
            if (is_dir($p)) $this->rrmdir($p);
            else @unlink($p);
        }
        @rmdir($dir);
    }
}

new WP_Table_JSON_Exporter_AJAX();
