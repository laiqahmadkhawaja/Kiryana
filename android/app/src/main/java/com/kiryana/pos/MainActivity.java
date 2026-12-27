package com.kiryana.pos;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.AlertDialog;
import android.content.ContentValues;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.content.res.AssetManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.provider.MediaStore;
import android.text.InputType;
import android.view.Gravity;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.PermissionRequest;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.CheckBox;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.RadioButton;
import android.widget.RadioGroup;
import android.widget.ScrollView;
import android.widget.TextView;
import android.widget.Toast;

import androidx.activity.result.ActivityResultLauncher;
import androidx.activity.result.contract.ActivityResultContracts;
import androidx.annotation.NonNull;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout;

import org.json.JSONObject;

import java.io.BufferedInputStream;
import java.io.BufferedReader;
import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.Map;
import java.util.zip.ZipEntry;
import java.util.zip.ZipInputStream;

public class MainActivity extends AppCompatActivity {

    private static final int PORT = 18080;
    private static final int REQ_CAMERA = 1001;
    private static final String BASE_URL = "http://127.0.0.1:" + PORT + "/";
    private static final String OTA_VERSION_URL = "https://github.com/laiqahmadkhawaja/Kiryana/releases/download/latest/version.json";
    private static final String OTA_ZIP_URL = "https://github.com/laiqahmadkhawaja/Kiryana/releases/download/latest/www-update.zip";

    private static final String PREFS_NAME = "kiryana_prefs";
    private static final String KEY_APP_MODE = "app_mode";         // "offline" | "online"
    private static final String KEY_SERVER_URL = "server_url";     // e.g. "https://store.example.com/"
    private static final String KEY_AUTO_FALLBACK = "auto_fallback";
    private static final String KEY_SYNC_TOKEN = "sync_token";

    private WebView webView;
    private SwipeRefreshLayout swipeRefreshLayout;
    private ProgressBar topProgressBar;
    private LinearLayout loadingLayout;
    private Process phpProcess;
    private PermissionRequest pendingWebPermissionRequest;
    private ValueCallback<Uri[]> fileUploadCallback;
    private ActivityResultLauncher<Intent> fileChooserLauncher;
    private final StringBuilder phpLog = new StringBuilder();
    private volatile boolean runningOfflineFallback = false;
    private volatile boolean isSyncing = false;
    private volatile boolean reconnectMonitorRunning = false;
    private volatile long lastSnapshotSyncMs = 0L;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        if (savedInstanceState == null) {
            CookieManager cm = CookieManager.getInstance();
            cm.setAcceptCookie(true);
            cm.flush();
        }

        fileChooserLauncher = registerForActivityResult(
                new ActivityResultContracts.StartActivityForResult(),
                result -> {
                    if (fileUploadCallback != null) {
                        Uri[] results = null;
                        if (result.getResultCode() == RESULT_OK && result.getData() != null) {
                            Uri dataUri = result.getData().getData();
                            if (dataUri != null) {
                                results = new Uri[]{dataUri};
                            } else {
                                results = WebChromeClient.FileChooserParams.parseResult(result.getResultCode(), result.getData());
                            }
                        }
                        fileUploadCallback.onReceiveValue(results);
                        fileUploadCallback = null;
                    }
                }
        );

        FrameLayout root = new FrameLayout(this);

        webView = new WebView(this);
        webView.setVisibility(View.GONE);
        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setAllowFileAccess(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(true);
        settings.setSupportMultipleWindows(false);
        settings.setMediaPlaybackRequiresUserGesture(false);

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return false;
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                if (swipeRefreshLayout != null && swipeRefreshLayout.isRefreshing()) {
                    swipeRefreshLayout.setRefreshing(false);
                }
                CookieManager.getInstance().flush();
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request != null && request.isForMainFrame()) {
                    SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
                    String mode = prefs.getString(KEY_APP_MODE, "offline");
                    boolean fallback = prefs.getBoolean(KEY_AUTO_FALLBACK, true);
                    String reqUrl = request.getUrl() != null ? request.getUrl().toString() : "";

                    // If online server failed mid-session and fallback is enabled, switch to offline automatically
                    if ("online".equals(mode) && fallback && !reqUrl.startsWith(BASE_URL)) {
                        runOnUiThread(() -> Toast.makeText(MainActivity.this, "انٹرنیٹ منقطع — آف لائن موڈ شروع ہو رہا ہے", Toast.LENGTH_LONG).show());
                        new Thread(() -> bootOfflineServer(true)).start();
                        return;
                    }
                    showErrorScreen("WebView Error: " + error.getDescription() + "\nURL: " + reqUrl);
                }
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int newProgress) {
                if (topProgressBar != null) {
                    if (newProgress < 100) {
                        if (topProgressBar.getVisibility() != View.VISIBLE) {
                            topProgressBar.setVisibility(View.VISIBLE);
                        }
                        topProgressBar.setProgress(newProgress);
                    } else {
                        topProgressBar.setVisibility(View.GONE);
                    }
                }
            }

            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                runOnUiThread(() -> {
                    boolean needsCamera = false;
                    for (String res : request.getResources()) {
                        if (PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(res)) {
                            needsCamera = true;
                            break;
                        }
                    }
                    if (needsCamera && ContextCompat.checkSelfPermission(MainActivity.this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
                        pendingWebPermissionRequest = request;
                        ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
                    } else {
                        request.grant(request.getResources());
                    }
                });
            }

            @Override
            public boolean onShowFileChooser(WebView webView, ValueCallback<Uri[]> filePathCallback, FileChooserParams fileChooserParams) {
                if (fileUploadCallback != null) {
                    fileUploadCallback.onReceiveValue(null);
                }
                fileUploadCallback = filePathCallback;
                try {
                    Intent intent = new Intent(Intent.ACTION_OPEN_DOCUMENT);
                    intent.addCategory(Intent.CATEGORY_OPENABLE);
                    intent.setType("*/*");
                    fileChooserLauncher.launch(intent);
                } catch (Exception e) {
                    try {
                        Intent fallback = new Intent(Intent.ACTION_GET_CONTENT);
                        fallback.addCategory(Intent.CATEGORY_OPENABLE);
                        fallback.setType("*/*");
                        fileChooserLauncher.launch(fallback);
                    } catch (Exception ex) {
                        fileUploadCallback.onReceiveValue(null);
                        fileUploadCallback = null;
                        Toast.makeText(MainActivity.this, "Cannot open file picker: " + ex.getMessage(), Toast.LENGTH_LONG).show();
                        return false;
                    }
                }
                return true;
            }
        });

        webView.addJavascriptInterface(new AndroidBridge(), "KiryanaAndroid");
        CookieManager.getInstance().setAcceptCookie(true);
        CookieManager.getInstance().setAcceptThirdPartyCookies(webView, true);

        webView.setDownloadListener((url, userAgent, contentDisposition, mimetype, contentLength) -> {
            String filename = URLUtil.guessFileName(url, contentDisposition, mimetype);
            if (!filename.endsWith(".db") && url.contains("backup.php")) {
                filename = "kiryana_db_backup.db";
            }
            String finalName = filename;
            String cookies = CookieManager.getInstance().getCookie(url);
            new Thread(() -> saveFileToDownloads(url, cookies, finalName, mimetype)).start();
        });

        swipeRefreshLayout = new SwipeRefreshLayout(this);
        swipeRefreshLayout.setColorSchemeColors(0xFF16A34A, 0xFF0284C7);
        swipeRefreshLayout.setOnChildScrollUpCallback((parent, child) -> webView != null && webView.getScrollY() > 0);
        swipeRefreshLayout.setOnRefreshListener(() -> {
            if (webView != null && webView.getVisibility() == View.VISIBLE) {
                webView.reload();
            } else {
                swipeRefreshLayout.setRefreshing(false);
            }
        });
        swipeRefreshLayout.addView(webView, new SwipeRefreshLayout.LayoutParams(
                SwipeRefreshLayout.LayoutParams.MATCH_PARENT,
                SwipeRefreshLayout.LayoutParams.MATCH_PARENT));

        root.addView(swipeRefreshLayout, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        topProgressBar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        topProgressBar.setMax(100);
        topProgressBar.setVisibility(View.GONE);
        topProgressBar.getProgressDrawable().setColorFilter(0xFF16A34A, android.graphics.PorterDuff.Mode.SRC_IN);
        int barH = (int) (3 * getResources().getDisplayMetrics().density);
        FrameLayout.LayoutParams barParams = new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT, barH, Gravity.TOP);
        root.addView(topProgressBar, barParams);

        // Loading overlay: app logo centered with circular loading animation around it
        loadingLayout = new LinearLayout(this);
        loadingLayout.setOrientation(LinearLayout.VERTICAL);
        loadingLayout.setGravity(Gravity.CENTER);
        loadingLayout.setBackgroundColor(0xFFF8FAFC);
        showLogoLoader();

        root.addView(loadingLayout, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        setContentView(root);

        if (ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            ActivityCompat.requestPermissions(this, new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
        }

        new Thread(this::bootHybridApp).start();
    }

    private void showLogoLoader() {
        loadingLayout.removeAllViews();
        loadingLayout.setGravity(Gravity.CENTER);
        float density = getResources().getDisplayMetrics().density;
        int ringSize = (int) (132 * density);
        int logoSize = (int) (84 * density);

        FrameLayout logoRing = new FrameLayout(this);
        ProgressBar pb = new ProgressBar(this, null, android.R.attr.progressBarStyleLarge);
        pb.getIndeterminateDrawable().setColorFilter(0xFF166534, android.graphics.PorterDuff.Mode.SRC_IN);
        FrameLayout.LayoutParams pbParams = new FrameLayout.LayoutParams(ringSize, ringSize);
        pbParams.gravity = Gravity.CENTER;
        logoRing.addView(pb, pbParams);

        ImageView logoImg = new ImageView(this);
        logoImg.setImageResource(R.mipmap.ic_launcher_round);
        FrameLayout.LayoutParams imgParams = new FrameLayout.LayoutParams(logoSize, logoSize);
        imgParams.gravity = Gravity.CENTER;
        logoRing.addView(logoImg, imgParams);

        loadingLayout.addView(logoRing, new LinearLayout.LayoutParams(ringSize, ringSize));
        loadingLayout.setVisibility(View.VISIBLE);
        webView.setVisibility(View.GONE);
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, @NonNull String[] permissions, @NonNull int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == REQ_CAMERA && pendingWebPermissionRequest != null) {
            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                pendingWebPermissionRequest.grant(pendingWebPermissionRequest.getResources());
            } else {
                pendingWebPermissionRequest.deny();
            }
            pendingWebPermissionRequest = null;
        }
    }

    private void appendLog(String line) {
        synchronized (phpLog) {
            if (phpLog.length() > 4000) {
                phpLog.delete(0, phpLog.length() - 2000);
            }
            phpLog.append(line).append("\n");
        }
    }

    private void showErrorScreen(String msg) {
        runOnUiThread(() -> {
            String exitInfo = "";
            if (phpProcess != null) {
                try {
                    exitInfo = "\nPHP Exit Code: " + phpProcess.exitValue();
                } catch (IllegalThreadStateException e) {
                    exitInfo = "\nPHP Process: still running";
                }
            }
            String logs;
            synchronized (phpLog) {
                logs = phpLog.toString();
            }
            String fullMsg = msg + exitInfo + "\n\n--- Logs ---\n" + logs;

            loadingLayout.removeAllViews();
            loadingLayout.setGravity(Gravity.TOP);
            loadingLayout.setVisibility(View.VISIBLE);
            webView.setVisibility(View.GONE);

            ScrollView sv = new ScrollView(this);
            TextView tv = new TextView(this);
            tv.setText(fullMsg);
            tv.setPadding(32, 48, 32, 32);
            tv.setTextSize(13f);
            tv.setTextIsSelectable(true);
            sv.addView(tv);
            loadingLayout.addView(sv, new LinearLayout.LayoutParams(
                    LinearLayout.LayoutParams.MATCH_PARENT,
                    LinearLayout.LayoutParams.MATCH_PARENT));
        });
    }

    private void bootHybridApp() {
        SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
        String mode = prefs.getString(KEY_APP_MODE, "offline");
        String serverUrl = prefs.getString(KEY_SERVER_URL, "").trim();
        boolean autoFallback = prefs.getBoolean(KEY_AUTO_FALLBACK, true);

        if ("online".equals(mode) && !serverUrl.isEmpty()) {
            if (isServerReachable(serverUrl, 3000)) {
                runningOfflineFallback = false;
                runOnUiThread(() -> {
                    loadingLayout.setVisibility(View.GONE);
                    webView.setVisibility(View.VISIBLE);
                    webView.loadUrl(serverUrl);
                });
                return;
            } else if (autoFallback) {
                runOnUiThread(() -> Toast.makeText(this, "سرور دستیاب نہیں — آف لائن موڈ شروع ہو رہا ہے", Toast.LENGTH_LONG).show());
                bootOfflineServer(true);
                return;
            } else {
                showErrorScreen("Online server unreachable:\n" + serverUrl + "\n\nCheck internet or enable Offline Fallback in Server Settings.");
                return;
            }
        }

        bootOfflineServer(false);
    }

    private boolean isServerReachable(String rawUrl, int timeoutMs) {
        try {
            HttpURLConnection conn = (HttpURLConnection) new URL(rawUrl).openConnection();
            conn.setRequestMethod("HEAD");
            conn.setConnectTimeout(timeoutMs);
            conn.setReadTimeout(timeoutMs);
            conn.setInstanceFollowRedirects(true);
            int code = conn.getResponseCode();
            conn.disconnect();
            return code >= 200 && code < 500;
        } catch (Exception e) {
            appendLog("Online check failed: " + e.getMessage());
            return false;
        }
    }

    private void showServerSettingsDialog() {
        runOnUiThread(() -> {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
            String curMode = prefs.getString(KEY_APP_MODE, "offline");
            String curUrl = prefs.getString(KEY_SERVER_URL, "");
            boolean curFallback = prefs.getBoolean(KEY_AUTO_FALLBACK, true);

            LinearLayout layout = new LinearLayout(this);
            layout.setOrientation(LinearLayout.VERTICAL);
            int pad = (int) (20 * getResources().getDisplayMetrics().density);
            layout.setPadding(pad, pad, pad, pad);

            RadioGroup rg = new RadioGroup(this);
            RadioButton rbOffline = new RadioButton(this);
            rbOffline.setText("آف لائن موڈ (Offline - Phone SQLite)");
            rbOffline.setId(View.generateViewId());

            RadioButton rbOnline = new RadioButton(this);
            rbOnline.setText("آن لائن سرور موڈ (Online Live Server)");
            rbOnline.setId(View.generateViewId());

            rg.addView(rbOffline);
            rg.addView(rbOnline);
            if ("online".equals(curMode)) {
                rbOnline.setChecked(true);
            } else {
                rbOffline.setChecked(true);
            }
            layout.addView(rg);

            TextView lbl = new TextView(this);
            lbl.setText("سرور URL (صرف آن لائن موڈ کے لیے):");
            lbl.setPadding(0, 18, 0, 6);
            layout.addView(lbl);

            EditText urlInput = new EditText(this);
            urlInput.setHint("https://store.yourdomain.com/");
            urlInput.setText(curUrl);
            urlInput.setInputType(InputType.TYPE_TEXT_VARIATION_URI);
            urlInput.setSingleLine(true);
            layout.addView(urlInput);

            CheckBox cbFallback = new CheckBox(this);
            cbFallback.setText("انٹرنیٹ نہ ہونے پر خودکار آف لائن موڈ چلائیں (Auto Offline Fallback)");
            cbFallback.setChecked(curFallback);
            cbFallback.setPadding(0, 14, 0, 0);
            layout.addView(cbFallback);

            new AlertDialog.Builder(this)
                    .setTitle("ایپ موڈ و سرور سیٹنگز (Hybrid Mode)")
                    .setView(layout)
                    .setPositiveButton("محفوظ کریں اور ری لوڈ", (d, w) -> {
                        String chosenMode = rbOnline.isChecked() ? "online" : "offline";
                        String enteredUrl = urlInput.getText().toString().trim();
                        if ("online".equals(chosenMode)) {
                            if (enteredUrl.isEmpty()) {
                                Toast.makeText(this, "برائے مہربانی سرور URL درج کریں!", Toast.LENGTH_LONG).show();
                                return;
                            }
                            if (!enteredUrl.startsWith("http://") && !enteredUrl.startsWith("https://")) {
                                enteredUrl = "https://" + enteredUrl;
                            }
                            if (!enteredUrl.endsWith("/")) {
                                enteredUrl += "/";
                            }
                        }
                        prefs.edit()
                                .putString(KEY_APP_MODE, chosenMode)
                                .putString(KEY_SERVER_URL, enteredUrl)
                                .putBoolean(KEY_AUTO_FALLBACK, cbFallback.isChecked())
                                .apply();

                        showLogoLoader();
                        new Thread(this::bootHybridApp).start();
                    })
                    .setNegativeButton("منسوخ", null)
                    .show();
        });
    }

    public class AndroidBridge {
        @JavascriptInterface
        public void openServerSettings() {
            showServerSettingsDialog();
        }

        @JavascriptInterface
        public boolean isOfflineFallback() {
            return runningOfflineFallback;
        }

        @JavascriptInterface
        public void saveSyncToken(String token) {
            if (token != null && !token.trim().isEmpty()) {
                getSharedPreferences(PREFS_NAME, MODE_PRIVATE)
                        .edit()
                        .putString(KEY_SYNC_TOKEN, token.trim())
                        .apply();
            }
        }

        @JavascriptInterface
        public String getPendingSyncJson() {
            if (!ensureLocalPhpRunning(false)) {
                return "{\"success\":false,\"items\":[]}";
            }
            String resp = httpGet(BASE_URL + "ajax/sync.php?action=get_pending", null, null);
            return resp != null ? resp : "{\"success\":false,\"items\":[]}";
        }

        @JavascriptInterface
        public void markSyncedJson(String resultJson) {
            if (resultJson == null || resultJson.isEmpty()) return;
            new Thread(() -> {
                if (ensureLocalPhpRunning(false)) {
                    httpPostJson(BASE_URL + "ajax/sync.php?action=mark_synced", resultJson, null, null);
                }
            }).start();
        }

        @JavascriptInterface
        public void saveOfflineSnapshot(String snapshotJson) {
            if (snapshotJson == null || snapshotJson.isEmpty()) return;
            new Thread(() -> {
                if (ensureLocalPhpRunning(false)) {
                    String res = httpPostJson(BASE_URL + "ajax/sync.php?action=import_snapshot", snapshotJson, null, null);
                    appendLog("Snapshot imported to offline SQLite: " + (res != null ? res : "null"));
                }
            }).start();
        }

        @JavascriptInterface
        public void triggerSync() {
            new Thread(() -> syncWithLiveServer(runningOfflineFallback)).start();
        }

        @JavascriptInterface
        public void exportSqliteBackup() {
            new Thread(() -> {
                File dbFile = new File(getFilesDir(), "kiryana.db");
                if (!dbFile.exists()) {
                    notifyBackupResult(false, "Database file not found at " + dbFile.getAbsolutePath());
                    return;
                }
                String ts = new java.text.SimpleDateFormat("yyyyMMdd_HHmmss", java.util.Locale.US).format(new java.util.Date());
                String filename = "kiryana_db_backup_" + ts + ".db";
                try (InputStream in = new FileInputStream(dbFile)) {
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                        ContentValues values = new ContentValues();
                        values.put(MediaStore.Downloads.DISPLAY_NAME, filename);
                        values.put(MediaStore.Downloads.MIME_TYPE, "application/octet-stream");
                        values.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS);
                        Uri uri = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);
                        if (uri == null) {
                            throw new IOException("MediaStore returned null URI");
                        }
                        try (OutputStream out = getContentResolver().openOutputStream(uri)) {
                            if (out == null) throw new IOException("Failed to open output stream");
                            copyStream(in, out);
                        }
                    } else {
                        File dir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS);
                        if (!dir.exists()) dir.mkdirs();
                        try (OutputStream out = new FileOutputStream(new File(dir, filename))) {
                            copyStream(in, out);
                        }
                    }
                    notifyBackupResult(true, "بیک اپ محفوظ ہو گیا (Downloads/" + filename + ")");
                } catch (Exception e) {
                    notifyBackupResult(false, "Backup error: " + e.getMessage());
                }
            }).start();
        }
    }

    private void notifyBackupResult(boolean ok, String message) {
        runOnUiThread(() -> {
            Toast.makeText(MainActivity.this, message, Toast.LENGTH_LONG).show();
            if (webView != null) {
                String js = "if(window.onAndroidBackupResult){window.onAndroidBackupResult("
                        + (ok ? "true" : "false") + "," + JSONObject.quote(message) + ");}";
                webView.evaluateJavascript(js, null);
            }
        });
    }

    private void saveFileToDownloads(String fileUrl, String cookies, String filename, String mimetype) {
        try {
            HttpURLConnection conn = (HttpURLConnection) new URL(fileUrl).openConnection();
            if (cookies != null && !cookies.isEmpty()) {
                conn.setRequestProperty("Cookie", cookies);
            }
            conn.setConnectTimeout(5000);
            conn.setReadTimeout(30000);
            int code = conn.getResponseCode();
            if (code != 200) {
                conn.disconnect();
                runOnUiThread(() -> Toast.makeText(this, "Download failed (" + code + ")", Toast.LENGTH_LONG).show());
                return;
            }

            try (InputStream in = conn.getInputStream()) {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    ContentValues values = new ContentValues();
                    values.put(MediaStore.Downloads.DISPLAY_NAME, filename);
                    values.put(MediaStore.Downloads.MIME_TYPE, mimetype != null ? mimetype : "application/octet-stream");
                    values.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS);
                    Uri uri = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);
                    if (uri != null) {
                        try (OutputStream out = getContentResolver().openOutputStream(uri)) {
                            copyStream(in, out);
                        }
                    }
                } else {
                    File dir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS);
                    if (!dir.exists()) dir.mkdirs();
                    File outFile = new File(dir, filename);
                    try (OutputStream out = new FileOutputStream(outFile)) {
                        copyStream(in, out);
                    }
                }
            }
            conn.disconnect();
            runOnUiThread(() -> Toast.makeText(this, "بیک اپ محفوظ ہو گیا (Downloads): " + filename, Toast.LENGTH_LONG).show());
        } catch (Exception e) {
            runOnUiThread(() -> Toast.makeText(this, "Backup error: " + e.getMessage(), Toast.LENGTH_LONG).show());
        }
    }

    private void copyStream(InputStream in, OutputStream out) throws IOException {
        byte[] buf = new byte[8192];
        int len;
        while ((len = in.read(buf)) > 0) {
            out.write(buf, 0, len);
        }
    }

    private void checkAndApplyOtaUpdate(File wwwDir) {
        try {
            String localCommit = "";
            File localVerFile = new File(wwwDir, "ota_version.json");
            if (localVerFile.exists()) {
                try (FileInputStream fis = new FileInputStream(localVerFile)) {
                    byte[] data = readAllBytes(fis);
                    JSONObject obj = new JSONObject(new String(data, StandardCharsets.UTF_8));
                    localCommit = obj.optString("commit", "");
                }
            }

            HttpURLConnection conn = (HttpURLConnection) new URL(OTA_VERSION_URL).openConnection();
            conn.setConnectTimeout(2500);
            conn.setReadTimeout(2500);
            conn.setInstanceFollowRedirects(true);
            if (conn.getResponseCode() != 200) {
                conn.disconnect();
                return;
            }

            String remoteJson;
            try (InputStream is = conn.getInputStream()) {
                remoteJson = new String(readAllBytes(is), StandardCharsets.UTF_8);
            }
            conn.disconnect();

            JSONObject remoteObj = new JSONObject(remoteJson);
            String remoteCommit = remoteObj.optString("commit", "");
            if (remoteCommit.isEmpty() || remoteCommit.equals(localCommit)) {
                return;
            }

            HttpURLConnection zipConn = (HttpURLConnection) new URL(OTA_ZIP_URL).openConnection();
            zipConn.setConnectTimeout(5000);
            zipConn.setReadTimeout(20000);
            zipConn.setInstanceFollowRedirects(true);
            if (zipConn.getResponseCode() != 200) {
                zipConn.disconnect();
                return;
            }

            String canonicalDest = wwwDir.getCanonicalPath() + File.separator;
            try (ZipInputStream zis = new ZipInputStream(new BufferedInputStream(zipConn.getInputStream()))) {
                ZipEntry entry;
                byte[] buf = new byte[8192];
                while ((entry = zis.getNextEntry()) != null) {
                    File outFile = new File(wwwDir, entry.getName());
                    if (!outFile.getCanonicalPath().startsWith(canonicalDest)) {
                        continue;
                    }
                    if (entry.isDirectory()) {
                        outFile.mkdirs();
                    } else {
                        File parent = outFile.getParentFile();
                        if (parent != null && !parent.exists()) parent.mkdirs();
                        try (FileOutputStream fos = new FileOutputStream(outFile)) {
                            int len;
                            while ((len = zis.read(buf)) > 0) {
                                fos.write(buf, 0, len);
                            }
                        }
                    }
                    zis.closeEntry();
                }
            }
            zipConn.disconnect();
            appendLog("OTA updated to " + remoteCommit);
        } catch (Exception e) {
            appendLog("OTA skipped (offline or unavailable): " + e.getMessage());
        }
    }

    private byte[] readAllBytes(InputStream is) throws IOException {
        ByteArrayOutputStream baos = new ByteArrayOutputStream();
        byte[] buf = new byte[4096];
        int len;
        while ((len = is.read(buf)) > 0) {
            baos.write(buf, 0, len);
        }
        return baos.toByteArray();
    }

    private synchronized boolean ensureLocalPhpRunning(boolean allowOta) {
        try {
            if (phpProcess != null) {
                try {
                    phpProcess.exitValue();
                } catch (IllegalThreadStateException alive) {
                    if (waitForPort("127.0.0.1", PORT, 1500)) {
                        return true;
                    }
                }
            }

            File wwwDir = new File(getFilesDir(), "www");
            File dbFile = new File(getFilesDir(), "kiryana.db");
            File tmpDir = getCacheDir();

            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
            long currentVersion = 1;
            try {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                    currentVersion = getPackageManager().getPackageInfo(getPackageName(), 0).getLongVersionCode();
                } else {
                    currentVersion = getPackageManager().getPackageInfo(getPackageName(), 0).versionCode;
                }
            } catch (PackageManager.NameNotFoundException ignored) {}
            long extractedVersion = prefs.getLong("extracted_version", -1);

            if (!wwwDir.exists() || extractedVersion != currentVersion) {
                copyAssetFolder(getAssets(), "www", wwwDir);
                prefs.edit().putLong("extracted_version", currentVersion).apply();
            }

            if (allowOta) {
                checkAndApplyOtaUpdate(wwwDir);
            }

            File phpBin = new File(getApplicationInfo().nativeLibraryDir, "libphp_cli.so");
            appendLog("PHP bin: " + phpBin.getAbsolutePath() + " exists=" + phpBin.exists() + " canExec=" + phpBin.canExecute());
            if (!phpBin.exists()) {
                return false;
            }
            phpBin.setExecutable(true);

            ProcessBuilder pb = new ProcessBuilder(
                    phpBin.getAbsolutePath(),
                    "-d", "session.save_path=" + tmpDir.getAbsolutePath(),
                    "-d", "sys_temp_dir=" + tmpDir.getAbsolutePath(),
                    "-d", "upload_max_filesize=64M",
                    "-d", "post_max_size=64M",
                    "-d", "display_errors=1",
                    "-S", "127.0.0.1:" + PORT,
                    "-t", wwwDir.getAbsolutePath()
            );
            Map<String, String> env = pb.environment();
            env.put("KIRYANA_DB_DRIVER", "sqlite");
            env.put("KIRYANA_SQLITE_PATH", dbFile.getAbsolutePath());
            env.put("TMPDIR", tmpDir.getAbsolutePath());
            pb.redirectErrorStream(true);

            phpProcess = pb.start();

            new Thread(() -> {
                try (BufferedReader br = new BufferedReader(new InputStreamReader(phpProcess.getInputStream()))) {
                    String line;
                    while ((line = br.readLine()) != null) {
                        appendLog(line);
                    }
                } catch (IOException ignored) {}
            }).start();

            return waitForPort("127.0.0.1", PORT, 10000);
        } catch (Exception e) {
            appendLog("ensureLocalPhpRunning error: " + e.getMessage());
            return false;
        }
    }

    private void bootOfflineServer(boolean isFallback) {
        runningOfflineFallback = isFallback;
        if (ensureLocalPhpRunning(!isFallback)) {
            runOnUiThread(() -> {
                loadingLayout.setVisibility(View.GONE);
                webView.setVisibility(View.VISIBLE);
                webView.loadUrl(BASE_URL);
            });
            if (isFallback) {
                startReconnectMonitor();
            }
        } else {
            showErrorScreen("Failed to start local PHP server on port " + PORT);
        }
    }

    private void startReconnectMonitor() {
        if (reconnectMonitorRunning) return;
        reconnectMonitorRunning = true;
        new Thread(() -> {
            try {
                while (runningOfflineFallback && !isFinishing()) {
                    Thread.sleep(15000);
                    if (!runningOfflineFallback || isFinishing()) break;
                    SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
                    String serverUrl = prefs.getString(KEY_SERVER_URL, "").trim();
                    if (!serverUrl.isEmpty() && isServerReachable(serverUrl, 2500)) {
                        syncWithLiveServer(true);
                        break;
                    }
                }
            } catch (InterruptedException ignored) {
            } finally {
                reconnectMonitorRunning = false;
            }
        }).start();
    }

    private void syncWithLiveServer(boolean switchBackToOnlineIfSuccess) {
        if (isSyncing) return;
        isSyncing = true;
        try {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
            String serverUrl = prefs.getString(KEY_SERVER_URL, "").trim();
            if (serverUrl.isEmpty() || !isServerReachable(serverUrl, 2500)) {
                return;
            }
            if (!ensureLocalPhpRunning(false)) {
                return;
            }

            String syncToken = prefs.getString(KEY_SYNC_TOKEN, "");
            String cookies = CookieManager.getInstance().getCookie(serverUrl);

            // 1. Push pending offline transactions from local SQLite -> Live Server
            String pendingResp = httpGet(BASE_URL + "ajax/sync.php?action=get_pending", null, null);
            if (pendingResp != null) {
                JSONObject pendingJson = new JSONObject(pendingResp);
                org.json.JSONArray items = pendingJson.optJSONArray("items");
                if (items != null && items.length() > 0) {
                    JSONObject pushBody = new JSONObject();
                    pushBody.put("items", items);
                    String pushResp = httpPostJson(serverUrl + "ajax/sync.php?action=push_batch", pushBody.toString(), cookies, syncToken);
                    if (pushResp != null) {
                        JSONObject pushResJson = new JSONObject(pushResp);
                        if (pushResJson.optBoolean("success", false)) {
                            httpPostJson(BASE_URL + "ajax/sync.php?action=mark_synced", pushResp, null, null);
                            int syncedCount = pushResJson.optJSONArray("synced_uuids") != null
                                    ? pushResJson.optJSONArray("synced_uuids").length() : 0;
                            if (syncedCount > 0) {
                                runOnUiThread(() -> Toast.makeText(this,
                                        syncedCount + " آف لائن بل لائیو سرور پر سنک ہو گئے!",
                                        Toast.LENGTH_LONG).show());
                            }
                        }
                    }
                }
            }

            // 2. Pull fresh master snapshot from Live Server -> local SQLite cache
            String snapResp = httpGet(serverUrl + "ajax/sync.php?action=export_snapshot", cookies, syncToken);
            if (snapResp != null) {
                JSONObject snapJson = new JSONObject(snapResp);
                if (snapJson.optBoolean("success", false)) {
                    httpPostJson(BASE_URL + "ajax/sync.php?action=import_snapshot", snapResp, null, null);
                }
            }

            if (switchBackToOnlineIfSuccess && runningOfflineFallback) {
                runningOfflineFallback = false;
                runOnUiThread(() -> {
                    Toast.makeText(this, "انٹرنیٹ بحال — آن لائن سرور پر واپس جا رہے ہیں", Toast.LENGTH_SHORT).show();
                    if (webView != null) {
                        webView.loadUrl(serverUrl);
                    }
                });
            }
        } catch (Exception e) {
            appendLog("syncWithLiveServer error: " + e.getMessage());
        } finally {
            isSyncing = false;
        }
    }

    private String httpGet(String urlStr, String cookies, String syncToken) {
        HttpURLConnection conn = null;
        try {
            conn = (HttpURLConnection) new URL(urlStr).openConnection();
            conn.setConnectTimeout(4000);
            conn.setReadTimeout(12000);
            if (cookies != null && !cookies.isEmpty()) {
                conn.setRequestProperty("Cookie", cookies);
            }
            if (syncToken != null && !syncToken.isEmpty()) {
                conn.setRequestProperty("X-Sync-Token", syncToken);
            }
            if (conn.getResponseCode() != 200) return null;
            try (InputStream is = conn.getInputStream()) {
                return new String(readAllBytes(is), StandardCharsets.UTF_8);
            }
        } catch (Exception e) {
            return null;
        } finally {
            if (conn != null) conn.disconnect();
        }
    }

    private String httpPostJson(String urlStr, String jsonBody, String cookies, String syncToken) {
        HttpURLConnection conn = null;
        try {
            conn = (HttpURLConnection) new URL(urlStr).openConnection();
            conn.setRequestMethod("POST");
            conn.setDoOutput(true);
            conn.setConnectTimeout(4000);
            conn.setReadTimeout(15000);
            conn.setRequestProperty("Content-Type", "application/json; charset=utf-8");
            if (cookies != null && !cookies.isEmpty()) {
                conn.setRequestProperty("Cookie", cookies);
            }
            if (syncToken != null && !syncToken.isEmpty()) {
                conn.setRequestProperty("X-Sync-Token", syncToken);
            }
            try (OutputStream os = conn.getOutputStream()) {
                os.write(jsonBody.getBytes(StandardCharsets.UTF_8));
            }
            if (conn.getResponseCode() != 200) return null;
            try (InputStream is = conn.getInputStream()) {
                return new String(readAllBytes(is), StandardCharsets.UTF_8);
            }
        } catch (Exception e) {
            return null;
        } finally {
            if (conn != null) conn.disconnect();
        }
    }

    private boolean waitForPort(String host, int port, int timeoutMs) {
        long deadline = System.currentTimeMillis() + timeoutMs;
        while (System.currentTimeMillis() < deadline) {
            try (Socket s = new Socket()) {
                s.connect(new InetSocketAddress(host, port), 200);
                return true;
            } catch (IOException ignored) {
                try {
                    Thread.sleep(150);
                } catch (InterruptedException ie) {
                    return false;
                }
            }
        }
        return false;
    }

    private void copyAssetFolder(AssetManager assets, String assetPath, File destDir) throws IOException {
        String[] list = assets.list(assetPath);
        if (list == null || list.length == 0) {
            copyAssetFile(assets, assetPath, destDir);
            return;
        }
        if (!destDir.exists() && !destDir.mkdirs()) {
            throw new IOException("Failed to create directory: " + destDir);
        }
        for (String name : list) {
            copyAssetFolder(assets, assetPath + "/" + name, new File(destDir, name));
        }
    }

    private void copyAssetFile(AssetManager assets, String assetPath, File destFile) throws IOException {
        File parent = destFile.getParentFile();
        if (parent != null && !parent.exists()) {
            parent.mkdirs();
        }
        try (InputStream in = assets.open(assetPath);
             OutputStream out = new FileOutputStream(destFile)) {
            byte[] buf = new byte[8192];
            int len;
            while ((len = in.read(buf)) > 0) {
                out.write(buf, 0, len);
            }
        }
    }

    public void printCurrentPage() {
        PrintManager printManager = (PrintManager) getSystemService(Context.PRINT_SERVICE);
        if (printManager != null && webView != null) {
            PrintDocumentAdapter adapter = webView.createPrintDocumentAdapter("KiryanaPOS-Receipt");
            printManager.print("KiryanaPOS-Receipt", adapter, new PrintAttributes.Builder().build());
        }
    }

    @Override
    public void onBackPressed() {
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
        } else {
            super.onBackPressed();
        }
    }

    @Override
    protected void onDestroy() {
        if (phpProcess != null) {
            phpProcess.destroy();
            phpProcess = null;
        }
        super.onDestroy();
    }
}
