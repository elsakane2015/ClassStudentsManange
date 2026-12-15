import SwiftUI
import UIKit

final class AppDelegate: NSObject, UIApplicationDelegate {
    func application(
        _ application: UIApplication,
        didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]? = nil
    ) -> Bool {
        _ = PushNotificationManager.shared
        // 冷启动兜底：若系统通过 launchOptions 携带了远程通知载荷，提前写入待跳转路由
        if let remoteUserInfo = launchOptions?[.remoteNotification] as? [AnyHashable: Any] {
            Task { @MainActor in
                PushNotificationManager.shared.handleRemoteNotificationUserInfo(remoteUserInfo)
            }
        }
        return true
    }

    func application(
        _ application: UIApplication,
        didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data
    ) {
        Task { @MainActor in
            PushNotificationManager.shared.handleRegisteredDeviceToken(deviceToken)
        }
    }

    func application(
        _ application: UIApplication,
        didFailToRegisterForRemoteNotificationsWithError error: Error
    ) {
        Task { @MainActor in
            PushNotificationManager.shared.handleFailedRemoteRegistration(error)
        }
    }
}

@main
struct SmartCampusApp: App {
    @UIApplicationDelegateAdaptor(AppDelegate.self) private var appDelegate
    @Environment(\.scenePhase) private var scenePhase
    @State private var session = SessionManager.shared
    @State private var serverConfig = ServerConfigManager.shared
    @State private var needsRefreshOnActive = false

    var body: some Scene {
        WindowGroup {
            Group {
                if session.isBootstrapping {
                    LaunchSplashView()
                } else if !serverConfig.isConfigured {
                    NavigationStack {
                        ServerSetupView(isInitialSetup: true)
                    }
                } else if session.isAuthenticated, let user = session.currentUser {
                    RoleBasedTabView(user: user)
                } else {
                    NavigationStack {
                        LoginView()
                    }
                }
            }
            .task {
                await session.bootstrap()
            }
            .onChange(of: scenePhase) { _, newPhase in
                if newPhase == .background {
                    needsRefreshOnActive = true
                } else if newPhase == .active, session.isAuthenticated {
                    let shouldRefreshData = needsRefreshOnActive
                    needsRefreshOnActive = false
                    Task {
                        if shouldRefreshData {
                            PushNotificationManager.shared.notifyDataRefreshNeeded()
                        }
                        await PushNotificationManager.shared.syncOnForegroundIfAuthenticated()
                        await PushNotificationManager.shared.refreshUnreadCount()
                    }
                }
            }
        }
    }
}

private struct LaunchSplashView: View {
    var body: some View {
        ZStack {
            SCTheme.background.ignoresSafeArea()
            VStack(spacing: 16) {
                Image(systemName: "graduationcap.circle.fill")
                    .font(.system(size: 72))
                    .foregroundStyle(SCTheme.primary)
                Text(ServerConfigManager.shared.activeSchoolName)
                    .font(.title2.bold())
                ProgressView("正在连接校园服务...")
                    .font(.footnote)
                    .foregroundStyle(.secondary)
            }
        }
    }
}
