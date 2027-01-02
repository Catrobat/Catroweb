@api @moderation
Feature: Deleting a project closes the pending reports of the project and its comments

  Background:
    Given there are users:
      | id | name     | verified |
      | 1  | Catrobat | true     |
      | 2  | User2    | true     |
    And there are projects:
      | id | name     | owned by |
      | 1  | project1 | Catrobat |
      | 2  | project2 | Catrobat |
    And there are moderation reports:
      | id                                   | reporter | content_type | content_id | category |
      | 00000000-0000-0000-0000-000000000101 | User2    | project      | 1          | spam     |
      | 00000000-0000-0000-0000-000000000102 | User2    | project      | 2          | spam     |
    And there are studios:
      | id | name    | description | is_public | allow_comments |
      | 1  | Studio1 | Test studio | true      | true           |
    And there are comments:
      | id | project_id | user  | text    | parent_id |
      | 11 | 1          | User2 | comment |           |
      | 12 | 1          | User2 | reply   | 11        |
      | 13 | 2          | User2 | other   |           |
    And there are studio comments:
      | id | studio_id | user  | comment |
      | 14 | 1         | User2 | studio  |
    And there are moderation reports:
      | id                                   | reporter | content_type | content_id | category |
      | 00000000-0000-0000-0000-000000000111 | User2    | comment      | 11         | spam     |
      | 00000000-0000-0000-0000-000000000112 | User2    | comment      | 12         | spam     |
      | 00000000-0000-0000-0000-000000000113 | User2    | comment      | 13         | spam     |
      | 00000000-0000-0000-0000-000000000114 | User2    | comment      | 14         | spam     |
      | 00000000-0000-0000-0000-000000000121 | User2    | user         | 2          | spam     |
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  Scenario: The owner deletes a reported project
    When I request "DELETE" "/api/projects/1"
    Then the response status code should be "204"
    And moderation report "00000000-0000-0000-0000-000000000101" should have state "closed"
    And moderation report "00000000-0000-0000-0000-000000000102" should have state "new"
    And moderation report "00000000-0000-0000-0000-000000000111" should have state "closed"
    And moderation report "00000000-0000-0000-0000-000000000112" should have state "closed"
    And moderation report "00000000-0000-0000-0000-000000000113" should have state "new"
    And moderation report "00000000-0000-0000-0000-000000000114" should have state "new"
    And moderation report "00000000-0000-0000-0000-000000000121" should have state "new"
    And the reporter "User2" should have no decided report and no notification

  Scenario: The reporter no longer sees the closed report
    When I request "DELETE" "/api/projects/1"
    And I use a valid JWT Bearer token for "User2"
    And I request "GET" "/api/users/me/reports?limit=20"
    Then the response status code should be "200"
    And the client response should not contain "00000000-0000-0000-0000-000000000101"
    And the client response should contain "00000000-0000-0000-0000-000000000102"

  Scenario: Reports on a project under evidence hold stay pending
    Given the project "1" is under evidence hold
    When I request "DELETE" "/api/projects/1"
    Then the response status code should be "204"
    And moderation report "00000000-0000-0000-0000-000000000101" should have state "new"
    And moderation report "00000000-0000-0000-0000-000000000111" should have state "new"

  Scenario: Evidence hold on a single comment keeps its reports pending
    Given the comment "12" is under evidence hold
    When I request "DELETE" "/api/projects/1"
    Then the response status code should be "204"
    And moderation report "00000000-0000-0000-0000-000000000112" should have state "new"

  Scenario: A project already hidden by moderation
    Given there are projects:
      | id | name     | owned by | auto_hidden |
      | 3  | project3 | Catrobat | true        |
    And there are moderation reports:
      | id                                   | reporter | content_type | content_id | category |
      | 00000000-0000-0000-0000-000000000103 | User2    | project      | 3          | spam     |
    When I request "DELETE" "/api/projects/3"
    Then the response status code should be "204"
    And moderation report "00000000-0000-0000-0000-000000000103" should have state "closed"

  Scenario: A deleted project cannot be reported anymore
    When I request "DELETE" "/api/projects/1"
    And I use a valid JWT Bearer token for "User2"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    And I request "POST" "/api/projects/1/report"
    Then the response status code should be "404"
