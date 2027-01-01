@web @security
Feature:
  As a user, I want to login or request my password

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |

  Scenario: Request password should work
    Given I am on "/app/login"
    And I wait for the page to be loaded
    When I click "#pw-request"
    And I wait for the page to be loaded
    Then I should be on "/app/reset-password"
    And I wait for the page to be loaded
    When I fill in "email" with "abcd@gmail.com"
    And I press "Send reset email"
    Then I wait for the page to be loaded
    And I should see "If an account matching your email exists"

  Scenario: Pressing Enter in the email field should request the password reset
    Given I am on "/app/reset-password"
    And I wait for the page to be loaded
    When I fill in "email" with "abcd@gmail.com"
    And I press enter in the element "#email"
    Then I wait for the page to be loaded
    And I should see "If an account matching your email exists"

  Scenario: Reset link should show the new password form and change the password
    Given user "Catrobat" has refresh sessions "reset-session-one,reset-session-two"
    When I open the password reset link for "Catrobat"
    And I wait for the page to be loaded
    Then I should be on "/app/reset-password/reset"
    And I should see "Reset your password"
    When I fill in "change_password_form[plainPassword][first]" with "MyNewPassword123"
    And I fill in "change_password_form[plainPassword][second]" with "MyNewPassword123"
    And I press "Reset password"
    And I wait for the page to be loaded
    Then I should be on "/app/"
    And user "Catrobat" should have "0" refresh sessions
    And refresh session "reset-session-one" should be revoked
    And refresh session "reset-session-two" should be revoked
    When I log in as "Catrobat" with the password "MyNewPassword123"
    Then I should be logged in

  Scenario: Resetting the password signs the browser out, not only the API cookies
    Given I log in as "Catrobat"
    And I should be logged in
    When I open the password reset link for "Catrobat"
    And I wait for the page to be loaded
    And I fill in "change_password_form[plainPassword][first]" with "MyNewPassword123"
    And I fill in "change_password_form[plainPassword][second]" with "MyNewPassword123"
    And I press "Reset password"
    And I wait for the page to be loaded
    Then I should be on "/app/"
    And I should be logged out
    And the element ".js-user-state" should have a attribute "data-is-user-logged-in" with value "false"

  Scenario: An account made by an OAuth sign-in needs its password to change the email once it has set one
    Given there are users:
      | id | name      | oauth_user |
      | 2  | OAuthUser | true       |
    And I log in as "OAuthUser"
    And I am on "/app/user"
    And I wait for the page to be loaded
    Then the element "#profile-email-current-password" should not exist
    When I open the password reset link for "OAuthUser"
    And I wait for the page to be loaded
    And I fill in "change_password_form[plainPassword][first]" with "MyNewPassword123"
    And I fill in "change_password_form[plainPassword][second]" with "MyNewPassword123"
    And I press "Reset password"
    And I wait for the page to be loaded
    And I log in as "OAuthUser" with the password "MyNewPassword123"
    And I am on "/app/user"
    And I wait for the page to be loaded
    Then the element "#profile-email-current-password" should exist
