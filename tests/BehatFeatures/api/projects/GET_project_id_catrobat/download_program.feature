@api
Feature: Download programs

  Background:
    Given there are users:
      | name     | password | id |
      | Catrobat | 12345    | 1  |
      | Other    | 12345    | 2  |
    And there are downloadable projects:
      | id | name      | description | owned by | downloads | views | upload time      | version | visible | private |
      | 1  | program 1 | p1          | Catrobat | 3         | 12    | 01.01.2013 12:00 | 0.8.5   | true    | false   |
      | 2  | program 2 |             | Catrobat | 33        | 9     | 01.02.2013 13:00 | 0.8.5   | false   | false   |
      | 3  | program 3 |             | Catrobat | 33        | 9     | 01.02.2013 13:00 | 0.8.5   | true    | true    |

  Scenario: Projects can be downloaded
    When I request "GET" "/api/projects/1/catrobat"
    Then i should receive a project file
    And the response code should be "200"

  Scenario: Invisible projects can't be downloaded
    When I request "GET" "/api/projects/2/catrobat"
    Then the response code should be "404"

  Scenario: Private projects can be downloaded!
    When I request "GET" "/api/projects/3/catrobat"
    Then the response code should be "200"

  Scenario: Projects can't be downloaded if they do not exist
    When I request "GET" "/api/projects/999/catrobat"
    Then the response code should be "404"

  Scenario: Projects whose files are missing on the server answer 404
    Given there are projects:
      | id | name           | owned by |
      | 4  | files are gone | Catrobat |
    And project "4" has no extracted files
    When I request "GET" "/api/projects/4/catrobat"
    Then the response code should be "404"

  Scenario: Projects download counter increases not when not authenticated
    When I request "GET" "/api/projects/1/catrobat"
    Then i should receive a project file
    And the response code should be "200"
    Then the project "1" should have "3" downloads

  Scenario: Projects download counter increases only once
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "GET" "/api/projects/1/catrobat"
    Then i should receive a project file
    And the response code should be "200"
    Then the project "1" should have "4" downloads
    When I request "GET" "/api/projects/1/catrobat"
    Then i should receive a project file
    And the response code should be "200"
    Then the project "1" should have "4" downloads

  Scenario: Debug-build projects are hidden from release builds
    Given there are downloadable projects:
      | id | name          | owned by | debug |
      | 5  | debug project | Catrobat | true  |
    And I use a release catroid build useragent
    When I request "GET" "/api/projects/5/catrobat"
    Then the response code should be "404"

  Scenario: Debug builds can download debug-build projects
    Given there are downloadable projects:
      | id | name          | owned by | debug |
      | 5  | debug project | Catrobat | true  |
    And I use a debug catroid build useragent
    When I request "GET" "/api/projects/5/catrobat"
    Then i should receive a project file
    And the response code should be "200"

  Scenario: The owner can download their own debug-build project from any client
    Given there are downloadable projects:
      | id | name          | owned by | debug |
      | 5  | debug project | Catrobat | true  |
    And I use a release catroid build useragent
    And I use a valid JWT Bearer token for "Catrobat"
    When I request "GET" "/api/projects/5/catrobat"
    Then i should receive a project file
    And the response code should be "200"

  Scenario: Other users cannot download someone's debug-build project
    Given there are downloadable projects:
      | id | name          | owned by | debug |
      | 5  | debug project | Catrobat | true  |
    And I use a release catroid build useragent
    And I use a valid JWT Bearer token for "Other"
    When I request "GET" "/api/projects/5/catrobat"
    Then the response code should be "404"
