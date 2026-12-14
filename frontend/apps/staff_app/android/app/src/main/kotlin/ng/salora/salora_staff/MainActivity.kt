package ng.salora.salora_staff

import android.content.pm.ApplicationInfo
import android.os.Bundle
import android.view.WindowManager
import io.flutter.embedding.android.FlutterFragmentActivity

// local_auth needs a FragmentActivity to show the system fingerprint/face prompt.
class MainActivity : FlutterFragmentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Patient data is on screen: block screenshots, screen recording and the recent-apps thumbnail.
        // Debug builds are left capturable so developers and testers can see and photograph the screens.
        val debuggable = (applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE) != 0
        if (!debuggable) window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
    }
}
