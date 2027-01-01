Feature: Admin Moderation API

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | User2    |
      | 3  | User3    |
    And the users are created at:
      | name     | created_at          |
      | Catrobat | 2024-01-01 12:00:00 |
      | User2    | 2024-01-01 12:00:00 |
      | User3    | 2024-01-01 12:00:00 |
    And there are admins:
      | name  |
      | Admin |
    And there are projects:
      | id | name     | owned by | description   |
      | 1  | project1 | Catrobat | mydescription |

  # ---------------------------------------------------------------------------
  # GET /api/moderation/reports
  # ---------------------------------------------------------------------------

  Scenario: Admin can list pending reports
    # Create a report first
    Given I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam", "note": "Test report"}
      """
    When I request "POST" "/api/projects/1/report"
    Then the response status code should be "201"
    # Now list as admin
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/moderation/reports?limit=20"
    Then the response status code should be "200"
    And the client response should contain "spam"
    And the client response should contain "Test report"

  Scenario: Non-admin cannot list reports (403)
    Given I use a valid JWT Bearer token for "User2"
    When I GET "/api/moderation/reports?limit=20"
    Then the response status code should be "403"

  Scenario: Unauthenticated cannot list reports (401)
    When I GET "/api/moderation/reports?limit=20"
    Then the response status code should be "401"

  Scenario: Admin list reports returns empty when none exist
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/moderation/reports?limit=20"
    Then the response status code should be "200"
    And the client response should contain "has_more"

  # ---------------------------------------------------------------------------
  # PUT /api/moderation/reports/{id}/resolve
  # ---------------------------------------------------------------------------

  Scenario: Admin can accept a report
    # Create a report
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/projects/1/report"
    Then the response status code should be "201"
    # Resolve it as admin
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "accept"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"
    When I use a valid JWT Bearer token for "Catrobat"
    And I request "GET" "/api/notifications?type=all"
    Then the client response should contain "hid it because it breaks our community rules. Reason: it looked like spam."

  Scenario: A warning about an automatic image flag names the image, not its score
    Given there are moderation reports:
      | id                                   | reporter | content_type | content_id | category       | state | created_at          | note               | flagged_assets                                                                                          |
      | 00000000-0000-0000-0000-000000000002 |          | project      | 1          | sexual_content | new   | 2024-01-01 10:00:00 | Automatic: flagged | [{"type":"image","name":"0123456789abcdef0123456789abcdef_Parent Right Note Mom.png","score":0.993}] |
    And I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "warn", "message": "Please keep it kid-friendly."}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000002/resolve"
    Then the response status code should be "200"
    When I use a valid JWT Bearer token for "Catrobat"
    And I request "GET" "/api/notifications?type=all"
    Then the client response should contain "Please keep it kid-friendly. An image (Parent Right Note Mom) looked like adult content."
    And the client response should not contain "0.993"

  Scenario: Admin can reject a report
    # Create a report
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/projects/1/report"
    Then the response status code should be "201"
    # Reject it as admin
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "reject"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"

  Scenario: Rejecting one of several reports restores content that the community had hidden
    Given the project "project1" is auto-hidden
    And there are moderation reports:
      | id                                   | reporter | content_type | content_id | category | state | created_at          |
      | 00000000-0000-0000-0000-000000000011 | User2    | project      | 1          | spam     | new   | 2024-01-01 10:00:00 |
      | 00000000-0000-0000-0000-000000000012 | User3    | project      | 1          | spam     | new   | 2024-01-01 11:00:00 |
    When I GET "/api/projects/1"
    Then the response status code should be "404"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "reject"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000011/resolve"
    Then the response status code should be "200"
    When I use a valid JWT Bearer token for "User2"
    And I request "GET" "/api/projects/1"
    Then the response status code should be "200"

  Scenario: Rejecting a report on a banned user's profile does not lift the ban
    Given there are moderation reports:
      | id                                   | reporter | content_type | content_id | category              | state | created_at          |
      | 00000000-0000-0000-0000-000000000021 | User2    | project      | 1          | spam                  | new   | 2024-01-01 10:00:00 |
      | 00000000-0000-0000-0000-000000000022 | User3    | user         | 1          | inappropriate_profile | new   | 2024-01-01 11:00:00 |
    And I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "accept"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000021/resolve"
    Then the response status code should be "200"
    Given I have the following JSON request body:
      """
      {"action": "reject"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000022/resolve"
    Then the response status code should be "200"
    When I use a valid JWT Bearer token for "User2"
    And I request "GET" "/api/users/1"
    Then the response status code should be "404"

  Scenario: Resolve non-existent report returns 404
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "accept"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000009999/resolve"
    Then the response status code should be "404"

  Scenario: Resolve report with invalid action returns 422
    # Create a report
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/projects/1/report"
    Then the response status code should be "201"
    # Try invalid action
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "invalid_action"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "422"

  Scenario: Non-admin cannot resolve reports (403)
    Given I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "accept"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "403"

  Scenario: Resolving an already resolved report returns 400
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/projects/1/report"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "accept"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"
    And I have the following JSON request body:
      """
      {"action": "reject"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "400"

  Scenario: Report pagination cursor uses created_at and id ordering
    Given there are moderation reports:
      | id                                   | reporter | content_type | content_id | category | state | created_at           |
      | 00000000-0000-0000-0000-000000000101 | User2    | project      | 911        | spam     | new   | 2024-01-01 10:00:00 |
      | 00000000-0000-0000-0000-000000000102 | User2    | project      | 912        | spam     | new   | 2024-01-01 10:00:00 |
      | 00000000-0000-0000-0000-000000000103 | User2    | project      | 913        | spam     | new   | 2024-01-01 10:00:01 |
    And I use a valid JWT Bearer token for "Admin"
    When I GET "/api/moderation/reports?limit=2"
    Then the response status code should be "200"
    And the client response should contain "next_cursor"
    And the client response should contain "MjAyNC0wMS0wMVQxMDowMDowMCswMDowMHwwMDAwMDAwMC0wMDAwLTAwMDAtMDAwMC0wMDAwMDAwMDAxMDI="
    When I GET "/api/moderation/reports?limit=2&cursor=MjAyNC0wMS0wMVQxMDowMDowMCswMDowMHwwMDAwMDAwMC0wMDAwLTAwMDAtMDAwMC0wMDAwMDAwMDAxMDI="
    Then the response status code should be "200"
    And the client response should contain "913"
    And the client response should not contain "911"

  # ---------------------------------------------------------------------------
  # GET /api/moderation/appeals
  # ---------------------------------------------------------------------------

  Scenario: Admin can list pending appeals
    # Create hidden project and appeal
    Given the project "project1" is auto-hidden
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "My project was hidden unfairly"}
      """
    When I request "POST" "/api/projects/1/appeal"
    Then the response status code should be "201"
    # List as admin
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/moderation/appeals?limit=20"
    Then the response status code should be "200"
    And the client response should contain "hidden unfairly"

  Scenario: Non-admin cannot list appeals (403)
    Given I use a valid JWT Bearer token for "User2"
    When I GET "/api/moderation/appeals?limit=20"
    Then the response status code should be "403"

  # ---------------------------------------------------------------------------
  # PUT /api/moderation/appeals/{id}/resolve
  # ---------------------------------------------------------------------------

  Scenario: Admin can approve an appeal
    Given the project "project1" is auto-hidden
    And the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Wrongly hidden"}
      """
    When I request "POST" "/api/projects/1/appeal"
    Then the response status code should be "201"
    # Approve as admin
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "approve", "note": "Content reviewed and restored"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"

  Scenario: Admin can reject an appeal
    Given the project "project1" is auto-hidden
    And the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Please review my project"}
      """
    When I request "POST" "/api/projects/1/appeal"
    Then the response status code should be "201"
    # Reject as admin
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "reject", "note": "Content violates guidelines"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"

  Scenario: Resolve non-existent appeal returns 404
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "approve"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000009999/resolve"
    Then the response status code should be "404"

  Scenario: Resolve appeal with invalid action returns 422
    Given the project "project1" is auto-hidden
    And the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Please review"}
      """
    When I request "POST" "/api/projects/1/appeal"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "invalid_action"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "422"

  Scenario: Non-admin cannot resolve appeals (403)
    Given I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "approve"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "403"

  Scenario: Resolving an already resolved appeal returns 400
    Given the project "project1" is auto-hidden
    And the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Please restore"}
      """
    When I request "POST" "/api/projects/1/appeal"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "approve"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"
    And I have the following JSON request body:
      """
      {"action": "reject"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "400"

  Scenario: Appeal pagination cursor uses created_at and id ordering
    Given there are moderation appeals:
      | id                                   | appellant | content_type | content_id | reason   | state   | created_at           |
      | 00000000-0000-0000-0000-000000000201 | Catrobat  | project      | 921        | first    | pending | 2024-01-01 11:00:00 |
      | 00000000-0000-0000-0000-000000000202 | Catrobat  | project      | 922        | second   | pending | 2024-01-01 11:00:00 |
      | 00000000-0000-0000-0000-000000000203 | Catrobat  | project      | 923        | third    | pending | 2024-01-01 11:00:01 |
    And I use a valid JWT Bearer token for "Admin"
    When I GET "/api/moderation/appeals?limit=2"
    Then the response status code should be "200"
    And the client response should contain "next_cursor"
    And the client response should contain "MjAyNC0wMS0wMVQxMTowMDowMCswMDowMHwwMDAwMDAwMC0wMDAwLTAwMDAtMDAwMC0wMDAwMDAwMDAyMDI="
    When I GET "/api/moderation/appeals?limit=2&cursor=MjAyNC0wMS0wMVQxMTowMDowMCswMDowMHwwMDAwMDAwMC0wMDAwLTAwMDAtMDAwMC0wMDAwMDAwMDAyMDI="
    Then the response status code should be "200"
    And the client response should contain "923"
    And the client response should not contain "921"
