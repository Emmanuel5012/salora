package ng.salora.salora_staff

import android.content.pm.ApplicationInfo
import android.os.Bundle
import android.view.WindowManager
import io.flutter.embedding.android.FlutterActivity

class MainActivity : FlutterActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Patient data is on screen: block screenshots, screen recording and the recent-apps thumbnail.
        // Debug builds are left capturable so developers and testers can see and photograph the screens.
        val debuggable = (applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE) != 0
        if (!debuggable) window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
    }
}
