@web @system
Feature: Check system variables with admin rights

  Background:
    And there are users:
      | id | name         | role              |
      | 3  | NewUser      | ROLE_USER         |
      | 4  | PlainAdmin   | ROLE_ADMIN        |
      | 5  | Featured     | ROLE_FEATURED     |
      | 6  | Approve      | ROLE_APPROVE      |
      | 7  | MediaPackage | ROLE_MEDIAPACKAGE |
      | 8  | Statistics   | ROLE_STATISTICS   |
    And there are admins:
      | id | name  |
      | 2  | Admin |

  Scenario: Must not be able to see phpinfo if not logged in
    And I am on "/system/info/php"
    Then I should not see "PHP Version"

  Scenario: Must not be able to see phpinfo if logged in as user
    Given I log in as "NewUser"
    And I am on "/system/info/php"
    Then I should not see "PHP Version"

  Scenario: Must be able to see phpinfo if logged in as admin
    Given I log in as "Admin"
    And I am on "/system/info/php"
    Then I should see "PHP Version"

  Scenario: Must not be able to see phpinfo as admin without the super admin role
    Given I log in as "PlainAdmin"
    And I am on "/system/info/php"
    Then I should not see "PHP Version"

  Scenario: Must not be able to see db if not logged in
    And I am on "/system/info/db"
    Then I should not see "Database"

  Scenario: Must not be able to see db if logged in as user
    Given I log in as "NewUser"
    And I am on "/system/info/db"
    Then I should not see "Database"

  Scenario: Must be able to see db if logged in as admin
    Given I log in as "Admin"
    And I am on "/system/info/db"
    Then I should see "Database Variable"

  Scenario: Must be able to see db if logged in as admin without the super admin role
    Given I log in as "PlainAdmin"
    And I am on "/system/info/db"
    Then I should see "Database Variable"

  Scenario Outline: Must not be able to see system info with a scoped admin role
    Given I log in as "<name>"
    And I am on "/system/info/php"
    Then I should not see "PHP Version"
    When I am on "/system/info/db"
    Then I should not see "Database Variable"

    Examples:
      | name         |
      | Featured     |
      | Approve      |
      | MediaPackage |
      | Statistics   |
