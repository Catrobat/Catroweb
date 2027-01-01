@web @security
Feature:
  As a user, I want to login or request my password

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |

  Scenario: Login and logout
    Given I am on homepage
    And I wait for the page to be loaded
    And I open the menu
    Then I should see an "#btn-login" element
    When I click "#btn-login"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    And I wait for the page to be loaded
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    Then I press "Login"
    And I wait for the page to be loaded
    Then I should be logged in
    When I open the menu
    Then I should see "Catrobat"
    And I should see "Logout"
    When I click "#btn-logout"
    And I wait for the page to be loaded
    Then I should be logged out

  Scenario: Pressing Enter in the password field should log in
    Given I am on "/app/login"
    And I wait for the page to be loaded
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    When I press enter in the element "#password"
    And I wait for the page to be loaded
    Then I should be on "/app/"
    And I should be logged in

  Scenario: Try to login with wrong username should fail
    Given I am on "/app/login"
    And I wait for the page to be loaded
    And I fill in "_username" with "abcdefg"
    And I fill in "_password" with "123456"
    And I press "Login"
    And I wait for the page to be loaded
    Then I should see "Your password or username was incorrect."

  Scenario: The referer should work even after one failed login
    Given I am on homepage
    And I wait for the page to be loaded
    And I open the menu
    Then I should see an "#btn-login" element
    When I click "#btn-login"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    And I wait for the page to be loaded
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123"
    Then I press "Login"
    And I wait for the page to be loaded
    Then I should see "Your password or username was incorrect."
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    Then I press "Login"
    And I wait for the page to be loaded

  Scenario: When visiting the page directly to the login page, after login i should be on the index page
    Given  there are projects:
      | id | name      | owned by |
      | 1  | project 1 | Catrobat |
    And I am on "/app/login"
    And I wait for the page to be loaded
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    When I press "Login"
    And I wait for the page to be loaded
    Then I should be on "/app/"

  Scenario Outline: After logging in I should be on the page that asked me to log in
    Given there are studios:
      | id | name           | is_public |
      | 1  | Private studio | false     |
    And I am on "<page>"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    When I press "Login"
    And I wait for the element "<element>" to be visible
    Then I should be on "<page>"

    Examples:
      | page                  | element                  |
      | /app/project/upload   | #upload-drop-zone        |
      | /app/studio/create    | #studio-create-form      |
      | /app/studio/1         | #studio-header           |
      | /app/notifications    | .tab-pane.active         |
      | /app/reports          | .tab-pane.active         |
      | /app/achievements     | #unlocked-achievements   |
      | /app/follower         | #follower-section        |
      | /app/user             | #projects-tab            |

  Scenario: The password should be hidden as default behaviour
    Given I am on "/app/login"
    And I wait for the page to be loaded
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    Then the element "#password" should have type "password"
    But the element "#password" should not have type "text"
    And the ".password-toggle" element should contain "visibility"

  Scenario: It should be possible to change the visibility of the password
    Given I am on "/app/login"
    And I wait for the page to be loaded
    And I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    Then the element "#password" should have type "password"
    And the ".password-toggle" element should contain "visibility"
    But the element "#password" should not have type "text"
    When I click ".password-toggle"
    Then the element "#password" should have type "text"
    And the ".password-toggle" element should contain "visibility_off"
    But the element "#password" should not have type "password"
    When I click ".password-toggle"
    Then the element "#password" should have type "password"
    And the ".password-toggle" element should contain "visibility"
    But the element "#password" should not have type "text"
