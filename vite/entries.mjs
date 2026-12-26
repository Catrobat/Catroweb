export const jsEntries = {
  base_layout: './assets/Layout/Base.js',
  color_scheme: './assets/Layout/ColorScheme.js',
  layout_language_menu: './assets/Layout/LanguageMenu.js',

  index_page: './assets/Index/IndexPage.js',

  login_page: './assets/Security/LoginPage.js',
  registration_page: './assets/Security/RegistrationPage.js',
  complete_registration_page: './assets/Security/CompleteRegistrationPage.js',
  verify_email_pending_page: './assets/Security/VerifyEmailPendingPage.js',
  password_reset_page: './assets/Security/PasswordResetPage.js',
  request_to_reset_password_page: './assets/Security/RequestPasswordResetPage.js',

  search_page: './assets/Search/SearchPage.js',

  project_page: './assets/Project/ProjectPage.js',
  project_comments_page: './assets/Project/ProjectCommentsPage.js',
  project_code_statistics_inline: './assets/Project/CodeStatisticsInline.js',
  project_code_view_inline: './assets/Project/CodeViewInline.js',
  projects_browse_page: './assets/Project/ProjectsBrowsePage.js',
  project_upload_page: './assets/Project/ProjectUploadPage.js',

  user_achievements_page: './assets/User/AchievementsPage.js',
  user_notifications_page: './assets/User/NotificationsPage.js',
  user_reports_page: './assets/User/ReportsPage.js',
  user_my_profile_page: './assets/User/MyProfilePage.js',
  user_profile_page: './assets/User/ProfilePage.js',
  user_follower_overview: './assets/User/FollowerOverview.js',
  user_profile_studios: './assets/User/ProfileStudios.js',

  media_library_overview_page: './assets/MediaLibrary/OverviewPage.js',
  media_library_category_detail_page: './assets/MediaLibrary/CategoryDetailPage.js',

  studio_detail_page: './assets/Studio/StudioDetailPage.js',
  studios_page: './assets/Studio/StudiosPage.js',
  studio_create_page: './assets/Studio/CreatePage.js',
  studio_join_with_code_page: './assets/Studio/JoinWithCodePage.js',

  docs_page: './assets/Docs/DocsPage.js',

  admin_standard_layout: './assets/Admin/Layout.js',
  admin_user_communication_broadcast_notification:
    './assets/Admin/UserCommunication/BroadcastNotification.js',
  admin_user_communication_send_mail: './assets/Admin/UserCommunication/SendMail.js',
  admin_user_communication_maintenance_information_icon_list:
    './assets/Admin/UserCommunication/MaintenanceInformation/IconList.js',
}

export const cssEntries = {
  // Bootstrap loads before base_layout; right-to-left locales get its mirrored build instead of the default one.
  bootstrap_ltr: './assets/Layout/Bootstrap.css',
  bootstrap_rtl: './assets/Layout/BootstrapRtl.css',
  layout_multi_column_article: './assets/Layout/MultiColumnArticle.css',
  twig_bundle_error: './assets/bundles/TwigBundle/Exception/error.css',
  admin_system_management_db_updater_achievements: './assets/User/Achievements.css',

  // Themes — selected at runtime via request_theme.
  pocketcode: './assets/Theme/pocketcode.css',
  arduino: './assets/Theme/arduino.css',
  'create@school': './assets/Theme/create@school.css',
  embroidery: './assets/Theme/embroidery.css',
  luna: './assets/Theme/luna.css',
  phirocode: './assets/Theme/phirocode.css',
  pocketalice: './assets/Theme/pocketalice.css',
  pocketgalaxy: './assets/Theme/pocketgalaxy.css',
  mindstorms: './assets/Theme/mindstorms.css',
}
