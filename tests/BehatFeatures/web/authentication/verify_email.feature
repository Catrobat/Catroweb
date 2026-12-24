@web @authentication
Feature: Verify the email address

  People often register in the app and open the verification mail in another browser or mail app,
  where they are not logged in. The link must work there too.

  Background:
    Given there are users:
      | id | name  | verified |
      | 1  | Alice | false    |

  Scenario: The verification link works without being logged in
    When I open the email verification link for "Alice"
    And I wait for the page to be loaded
    And I log in as "Alice"
    And I am on "/app/"
    And I wait for the page to be loaded
    Then I should be on "/app/"

  Scenario: An unverified user who logs in is sent to the verify-pending page
    Given I log in as "Alice"
    And I am on "/app/"
    And I wait for the page to be loaded
    Then I should be on "/app/verify-pending"

  Scenario: An unverified user can correct a mistyped email address
    Given I log in as "Alice"
    And I am on "/app/verify-pending"
    And I wait for the page to be loaded
    When I click "summary"
    And I fill in "verify-pending-email" with "alice.corrected@catrobat.at"
    And I fill in "verify-pending-password" with "123456"
    And I click "[data-security--verify-pending-target='submit']"
    Then I wait for the element "[data-security--verify-pending-target='feedback']" to be visible
    And I should see "Done! We sent a new verification email"
    When I reload the page
    And I wait for the page to be loaded
    Then I should be on "/app/verify-pending"
    And the "verify-pending-email" field should contain "alice.corrected@catrobat.at"

  Scenario: A wrong password does not change the email address
    Given I log in as "Alice"
    And I am on "/app/verify-pending"
    And I wait for the page to be loaded
    When I click "summary"
    And I fill in "verify-pending-email" with "alice.corrected@catrobat.at"
    And I fill in "verify-pending-password" with "wrong-password"
    And I click "[data-security--verify-pending-target='submit']"
    Then I wait for the element "[data-security--verify-pending-target='feedback']" to be visible
    And I should see "Current password is wrong"
    When I reload the page
    And I wait for the page to be loaded
    Then the "verify-pending-email" field should contain "Alice@catrobat.at"

  Scenario: Submitting the unchanged email address does not claim that a mail was sent
    Given I log in as "Alice"
    And I am on "/app/verify-pending"
    And I wait for the page to be loaded
    When I click "summary"
    And I fill in "verify-pending-password" with "123456"
    And I click "[data-security--verify-pending-target='submit']"
    And I wait for AJAX to finish
    Then the element "[data-security--verify-pending-target='feedback']" should not be visible

  Scenario: An unverified user can open the password reset page
    Given I log in as "Alice"
    And I am on "/app/reset-password"
    And I wait for the page to be loaded
    Then I should be on "/app/reset-password"
