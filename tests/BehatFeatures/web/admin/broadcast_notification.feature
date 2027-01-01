@admin
Feature: Admin Broadcast Notification
  In order to send out notification to all users a broadcast system is needed

  Background:
    Given there are admins:
      | name     | email               |
      | Catrobat | dev1@pocketcode.org |
    And there are users:
      | name      | email               |
      | Catrobat2 | dev2@pocketcode.org |


  Scenario: Send out Notifications
    Given I log in as "Catrobat"
    And I am on "/admin/user-communication/notification/list"
    And I wait for the page to be loaded
    And the element "#msg" should be visible
    And I fill in "msg" with "Test Message"
    And I click on the button named "Send notifications"
    And I wait for AJAX to finish
    And I wait 2000 milliseconds
    Then I should see "Notifications sent to"
    When I am on "/app/notifications"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I should see text matching "Test Message"
    Then I logout
    When I log in as "Catrobat2"
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I should see text matching "Test Message"

  Scenario: Searching the admin sidebar does not send the message typed so far
    Given I log in as "Catrobat"
    And I am on "/admin/user-communication/notification/list"
    And I wait for the page to be loaded
    And the element "#msg" should be visible
    And I fill in "msg" with "Unsent draft"
    When I click ".sidebar-form button[type=submit]"
    And I wait for the page to be loaded
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    And I wait for the element "#no-notif-all" to be visible
    Then I should not see text matching "Unsent draft"

  Scenario: When no notification was sent out, I should not see a notification
    When I log in as "Catrobat2"
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should not see text matching "Test Title"
    And I should not see text matching "Test Message"
