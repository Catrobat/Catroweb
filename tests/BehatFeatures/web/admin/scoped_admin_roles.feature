@admin
Feature: Scoped admin roles
  A scoped admin role opens its own admin section and nothing an admin can do beyond that.

  Scenario Outline: A scoped admin can use the own section
    Given I am a user with role "<role>"
    When I GET "<page>"
    Then the response status code should be "200"

    Examples:
      | role              | page                                            |
      | ROLE_FEATURED     | /admin/featured/banner/list                     |
      | ROLE_APPROVE      | /admin/project/list                             |
      | ROLE_APPROVE      | /admin/project/approval/list                    |
      | ROLE_APPROVE      | /admin/comment/list                             |
      | ROLE_MEDIAPACKAGE | /admin/media-library/category/list              |
      | ROLE_MEDIAPACKAGE | /admin/media-library/asset/list                 |
      | ROLE_STATISTICS   | /admin/statistics/translation/project/custom/list |

  Scenario Outline: A scoped admin cannot open other sections
    Given I am a user with role "<role>"
    When I GET "<page>"
    Then the response status code should be "403"

    Examples:
      | role              | page                          |
      | ROLE_FEATURED     | /admin/user/list              |
      | ROLE_APPROVE      | /admin/moderation/report/list |
      | ROLE_MEDIAPACKAGE | /admin/featured/banner/list   |
      | ROLE_STATISTICS   | /admin/project/list           |

  Scenario Outline: A scoped admin sees the admin button
    Given I am a user with role "<role>"
    When I GET "/"
    Then the client response should contain "btn-admin"

    Examples:
      | role              |
      | ROLE_FEATURED     |
      | ROLE_APPROVE      |
      | ROLE_MEDIAPACKAGE |
      | ROLE_STATISTICS   |

  Scenario Outline: A scoped admin is denied by the moderation API
    Given I am a user with role "<role>"
    And I use a valid JWT Bearer token for "generatedBehatUser"
    When I request "GET" "/api/moderation/reports"
    Then the response status code should be "403"
    When I request "GET" "/api/moderation/appeals"
    Then the response status code should be "403"

    Examples:
      | role              |
      | ROLE_FEATURED     |
      | ROLE_APPROVE      |
      | ROLE_MEDIAPACKAGE |
      | ROLE_STATISTICS   |

  Scenario Outline: A scoped admin cannot open another section's custom admin pages
    Given there are users:
      | id | name  |
      | 2  | Owner |
    And there are projects:
      | id | name    | owned by |
      | 1  | project | Owner    |
    And I am a user with role "ROLE_MEDIAPACKAGE"
    And I do not follow redirects
    When I request "GET" "<page>"
    Then the response status code should be "403"

    Examples:
      | page                                                             |
      | /admin/project/approval/1/skip                                   |
      | /admin/user/data-report/2/retrieveUserData                       |
      | /admin/user-communication/email/list                             |
      | /admin/user-communication/email/preview?template=reset&username=Owner |
      | /admin/user-communication/notification/list                      |
      | /admin/system/feature-flag/list                                  |
      | /admin/system/background-tasks/list                              |
      | /admin/system/db/achievements/list                               |
      | /admin/system/db/extensions/list                                 |
      | /admin/system/db/flavors/list                                    |
      | /admin/system/db/special-updater/list                            |
      | /admin/system/db/tags/list                                       |

  Scenario Outline: A scoped admin cannot run another section's custom admin actions
    Given there are users:
      | id | name  |
      | 2  | Owner |
    And there are projects:
      | id | name    | owned by |
      | 1  | project | Owner    |
    And I am a user with role "ROLE_MEDIAPACKAGE"
    And I do not follow redirects
    When I request "POST" "<page>"
    Then the response status code should be "403"

    Examples:
      | page                                          |
      | /admin/project/1/hard-delete                  |
      | /admin/project/1/soft-delete                  |
      | /admin/project/1/toggle-protected             |
      | /admin/project/1/toggle-approved              |
      | /admin/project/approval/1/approve             |
      | /admin/project/approval/1/invisible           |
      | /admin/user-communication/email/send          |
      | /admin/system/maintenance/compressed          |
      | /admin/system/background-tasks/reset_cron_job |
      | /admin/system/db/tags/update_tags             |

  Scenario Outline: A scoped admin cannot resolve reports or appeals
    Given there are users:
      | id | name     |
      | 2  | Reporter |
      | 3  | Owner    |
    And there are projects:
      | id | name    | owned by |
      | 1  | project | Owner    |
    And there are moderation reports:
      | id                                   | reporter | content_type | content_id | category | state | created_at          |
      | 00000000-0000-0000-0000-000000000601 | Reporter | project      | 1          | spam     | new   | 2024-01-01 10:00:00 |
    And there are moderation appeals:
      | id                                   | appellant | content_type | content_id | reason | state   | created_at          |
      | 00000000-0000-0000-0000-000000000701 | Owner     | project      | 1          | review | pending | 2024-01-01 10:00:00 |
    And I am a user with role "<role>"
    And I do not follow redirects
    When I request "POST" "/admin/moderation/report/00000000-0000-0000-0000-000000000601/acceptReport"
    Then the response status code should be "403"
    When I request "POST" "/admin/moderation/report/00000000-0000-0000-0000-000000000601/rejectReport"
    Then the response status code should be "403"
    When I request "POST" "/admin/moderation/report/00000000-0000-0000-0000-000000000601/hideWarnReport"
    Then the response status code should be "403"
    When I request "POST" "/admin/moderation/report/00000000-0000-0000-0000-000000000601/warnReport"
    Then the response status code should be "403"
    When I request "POST" "/admin/moderation/appeal/00000000-0000-0000-0000-000000000701/approveAppeal"
    Then the response status code should be "403"
    When I request "POST" "/admin/moderation/appeal/00000000-0000-0000-0000-000000000701/rejectAppeal"
    Then the response status code should be "403"
    And moderation report "00000000-0000-0000-0000-000000000601" should have state "new"
    And moderation appeal "00000000-0000-0000-0000-000000000701" should have state "pending"

    Examples:
      | role              |
      | ROLE_FEATURED     |
      | ROLE_APPROVE      |
      | ROLE_MEDIAPACKAGE |
      | ROLE_STATISTICS   |

  Scenario: An authorized moderator can still resolve a report
    Given there are users:
      | id | name     |
      | 2  | Reporter |
      | 3  | Owner    |
    And there are projects:
      | id | name    | owned by |
      | 1  | project | Owner    |
    And there are moderation reports:
      | id                                   | reporter | content_type | content_id | category | state | created_at          |
      | 00000000-0000-0000-0000-000000000602 | Reporter | project      | 1          | spam     | new   | 2024-01-01 10:00:00 |
    And I am a logged in as super admin
    And I do not follow redirects
    When I request "POST" "/admin/moderation/report/00000000-0000-0000-0000-000000000602/acceptReport"
    Then the response status code should be "400"
    And moderation report "00000000-0000-0000-0000-000000000602" should have state "new"
    When I GET "/admin/moderation/report/list"
    And I submit the admin action "/admin/moderation/report/00000000-0000-0000-0000-000000000602/acceptReport"
    Then the response status code should be "302"
    And moderation report "00000000-0000-0000-0000-000000000602" should have state "accepted"

  Scenario: Auto-hidden projects are left to the moderation queue, not the approval screen
    Given there are users:
      | id | name  |
      | 2  | Owner |
    And there are projects:
      | id | name            | owned by | auto_hidden |
      | 1  | waiting project | Owner    | false       |
      | 2  | held project    | Owner    | true        |
    And I am a user with role "ROLE_APPROVE"
    When I GET "/admin/project/approval/list"
    Then the client response should contain "waiting project"
    And the client response should not contain "held project"
    When I GET "/admin/project/approval/1/show"
    And I submit the admin action "/admin/project/approval/2/approve"
    Then the project "held project" should not be approved
    When I GET "/admin/project/approval/1/show"
    And I submit the admin action "/admin/project/approval/2/invisible"
    Then the project "held project" should not be approved
    When I GET "/admin/project/approval/1/show"
    And I submit the admin action "/admin/project/approval/1/approve"
    Then the project "waiting project" should be approved

  Scenario Outline: A user with ROLE_ADMIN can open moderation sections
    Given I am a user with role "ROLE_ADMIN"
    When I GET "<page>"
    Then the response status code should be "200"

    Examples:
      | page                           |
      | /admin/moderation/report/list  |
      | /admin/moderation/appeal/list  |

  Scenario: A user with only ROLE_ADMIN cannot open super-admin sections
    Given I am a user with role "ROLE_ADMIN"
    When I GET "/admin/user/list"
    Then the response status code should be "403"
