package ng.salora.salora_staff

import android.os.Bundle
import android.view.WindowManager
import io.flutter.embedding.android.FlutterActivity

class MainActivity : FlutterActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Patient data is on screen: block screenshots, screen recording and the recent-apps thumbnail. (Written but not yet run on a device.)
        window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
    }
}
