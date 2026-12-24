package com.kiryana.pos;

import android.annotation.SuppressLint;
import android.content.Context;
import android.content.SharedPreferences;
import android.content.res.AssetManager;
import android.os.Bundle;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.view.Gravity;
import android.view.View;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import androidx.appcompat.app.AppCompatActivity;

import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.util.Map;

public class MainActivity extends AppCompatActivity {

    private static final int PORT = 18080;
    private static final String BASE_URL = "http://127.0.0.1:" + PORT + "/";
    private WebView webView;
    private LinearLayout loadingLayout;
    private Process phpProcess;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        FrameLayout root = new FrameLayout(this);

        webView = new WebView(this);
        webView.setVisibility(View.GONE);
        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setAllowFileAccess(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(true);
        settings.setSupportMultipleWindows(false);

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return false;
            }
        });

        webView.setWebChromeClient(new WebChromeClient());
        root.addView(webView, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        // Loading overlay
        loadingLayout = new LinearLayout(this);
        loadingLayout.setOrientation(LinearLayout.VERTICAL);
        loadingLayout.setGravity(Gravity.CENTER);
        loadingLayout.setBackgroundColor(0xFFF8FAFC);

        ProgressBar pb = new ProgressBar(this);
        loadingLayout.addView(pb);

        TextView tv = new TextView(this);
        tv.setText("Kiryana POS شروع ہو رہا ہے...\nStarting Offline Server...");
        tv.setGravity(Gravity.CENTER);
        tv.setPadding(32, 24, 32, 0);
        tv.setTextSize(16f);
        loadingLayout.addView(tv);

        root.addView(loadingLayout, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        setContentView(root);

        new Thread(this::bootOfflineServer).start();
    }

    private void bootOfflineServer() {
        try {
            File wwwDir = new File(getFilesDir(), "www");
            File dbFile = new File(getFilesDir(), "kiryana.db");

            SharedPreferences prefs = getSharedPreferences("kiryana_prefs", MODE_PRIVATE);
            long currentVersion = 1;
            try {
                if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.P) {
                    currentVersion = getPackageManager().getPackageInfo(getPackageName(), 0).getLongVersionCode();
                } else {
                    currentVersion = getPackageManager().getPackageInfo(getPackageName(), 0).versionCode;
                }
            } catch (Exception ignored) {}
            long extractedVersion = prefs.getLong("extracted_version", -1);

            if (!wwwDir.exists() || extractedVersion != currentVersion) {
                copyAssetFolder(getAssets(), "www", wwwDir);
                prefs.edit().putLong("extracted_version", currentVersion).apply();
            }

            File phpBin = new File(getApplicationInfo().nativeLibraryDir, "libphp_cli.so");
            if (!phpBin.exists()) {
                runOnUiThread(() -> Toast.makeText(this, "PHP binary missing in APK!", Toast.LENGTH_LONG).show());
                return;
            }
            phpBin.setExecutable(true);

            ProcessBuilder pb = new ProcessBuilder(
                    phpBin.getAbsolutePath(),
                    "-S", "127.0.0.1:" + PORT,
                    "-t", wwwDir.getAbsolutePath()
            );
            Map<String, String> env = pb.environment();
            env.put("KIRYANA_DB_DRIVER", "sqlite");
            env.put("KIRYANA_SQLITE_PATH", dbFile.getAbsolutePath());
            env.put("TMPDIR", getCacheDir().getAbsolutePath());
            pb.redirectErrorStream(true);

            phpProcess = pb.start();

            if (waitForPort("127.0.0.1", PORT, 10000)) {
                runOnUiThread(() -> {
                    loadingLayout.setVisibility(View.GONE);
                    webView.setVisibility(View.VISIBLE);
                    webView.loadUrl(BASE_URL);
                });
            } else {
                runOnUiThread(() -> Toast.makeText(this, "Failed to start local PHP server.", Toast.LENGTH_LONG).show());
            }
        } catch (Exception e) {
            runOnUiThread(() -> Toast.makeText(this, "Startup error: " + e.getMessage(), Toast.LENGTH_LONG).show());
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
