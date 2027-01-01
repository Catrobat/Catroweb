@web @follow
Feature: Follow feature on profiles

  Background:
    Given there are users:
      | id | name      |
      | 1  | Catrobat  |
      | 2  | Catrobat2 |
      | 3  | Catrobat3 |
      | 4  | Catrobat4 |
      | 5  | Catrobat5 |
      | 6  | Catrobat6 |
      | 7  | Catrobat7 |
      | 8  | Catrobat8 |

  Scenario: Follow button and counter should show up on Profile
    Given I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/user/2"
    And I wait for the page to be loaded
    And the element ".button-container" should be visible
    And the element ".profile-follow" should be visible
    And the element ".profile-follows" should not be visible

  Scenario: Follow when not logged in should redirect to login
    Given I am on "/app/user/1"
    And I wait for the page to be loaded
    And the element ".profile-follow" should be visible
    And I click ".profile-follow"
    And I wait for the page to be loaded
    Then I should be on "/app/login"

  Scenario: Follow user should follow and increase counter
    Given I log in as "Catrobat2"
    And I should be logged in
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I should see text matching "Follow"
    And I click ".profile-follow"
    And I wait for AJAX to finish
    Then I should be on "/app/user/1"
    And the element ".profile-follow" should not be visible
    And the element ".profile-follows" should be visible
    And I wait for the element "#followers-count" to contain "1"
    And the "#followers-count" element should contain "1"

  Scenario: Unfollow user should unfollow and decrease counter
    Given I log in as "Catrobat2"
    And I should be logged in
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element ".profile-follow" should be visible
    And I click ".follow-btn"
    And I wait for AJAX to finish
    Then I should be on "/app/user/1"
    And I should see "Following"
    And the element ".profile-follows" should be visible
    And I click ".unfollow-btn"
    And I wait for AJAX to finish
    And the element ".swal2-shown" should be visible
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then I should be on "/app/user/1"
    And the element ".profile-follows" should not be visible
    And the element ".profile-follow" should be visible
    And I wait for the element "#followers-count" to contain "0"
    And the "#followers-count" element should contain "0"

  Scenario: Follower page tabs should show correct counts
    Given there are followers:
      | name     | following |
      | Catrobat2 | Catrobat |
      | Catrobat3 | Catrobat |
      | Catrobat  | Catrobat4 |
    And I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#followers-count" to contain "2"
    And the "#followers-count" element should contain "2"
    And I wait for the element "#following-count" to contain "1"
    And the "#following-count" element should contain "1"

  Scenario: Follower page tabs should show 0 when user has no followers
    Given I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#followers-count" to contain "0"
    And the "#followers-count" element should contain "0"
    And I wait for the element "#following-count" to contain "0"
    And the "#following-count" element should contain "0"

  Scenario: Following section should show appropriate information:
    Given I log in as "Catrobat2"
    And I should be logged in
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element ".profile-follow" should be visible
    And I click ".profile-follow"
    And I wait for AJAX to finish
    Then I should be on "/app/user/1"
    Then I am on "/app/follower"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element "#follows-tab" should be visible
    And the element "#follower-tab" should be visible
    And I click "#follows-tab"
    And I wait for AJAX to finish
    And I wait 500 milliseconds
    And I should see text matching "Catrobat"
    And the element ".following-item-1" should be visible
    And the element ".following-item-1 .unfollow-btn" should be visible

  Scenario: Follower section should show appropriate information:
    Given I log in as "Catrobat2"
    And I should be logged in
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element ".profile-follow" should be visible
    And I click ".profile-follow"
    And I wait for AJAX to finish
    Then I should be on "/app/user/1"
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element "#follows-tab" should be visible
    And the element "#follower-tab" should be visible
    And I click "#follows-tab"
    And I wait for AJAX to finish
    And I should see text matching "Catrobat"
    And I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element "#follows-tab" should be visible
    And the element "#follower-tab" should be visible
    And I click "#follower-tab"
    And I wait for AJAX to finish
    And I wait 500 milliseconds
    And the element ".follower-item-2" should be visible
    And the element ".follower-item-2 .follow-btn" should be visible
    And I should see text matching "Catrobat2"
    And the element ".follow-btn" should be visible

  Scenario: Following other users should be possible directly from the Follower page:
    Given I log in as "Catrobat2"
    And I should be logged in
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element ".profile-follow" should be visible
    And I click ".profile-follow"
    And I wait for AJAX to finish
    Then I should be on "/app/user/1"
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element "#follows-tab" should be visible
    And the element "#follower-tab" should be visible
    And I click "#follows-tab"
    And I wait for AJAX to finish
    And I wait 500 milliseconds
    And the element ".following-item-1" should be visible
    And the element ".following-item-1 .unfollow-btn" should be visible
    And I should see text matching "Catrobat"
    And I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element "#follows-tab" should be visible
    And the element "#follower-tab" should be visible
    And I click "#follower-tab"
    And I wait for AJAX to finish
    And I wait 500 milliseconds
    And the element ".follower-item-2" should be visible
    And the element ".follower-item-2 .follow-btn" should be visible
    And I should see text matching "Catrobat2"
    And I click ".follower-item-2 .follow-btn"
    And I wait for AJAX to finish
    Then I should be on "/app/follower"
    And I wait for AJAX to finish
    And I click "#follows-tab"
    And I wait for AJAX to finish
    And I wait 500 milliseconds
    And the element ".following-item-2" should be visible
    And the element ".following-item-2 .unfollow-btn" should be visible

  Scenario: Following sends a notification:
    Given I log in as "Catrobat2"
    And I should be logged in
    And I am on "/app/user/3"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see text matching "Follow"
    And I click ".profile-follow"
    And I wait for AJAX to finish
    Then I should be on "/app/user/3"
    Then I should see "Following"
    Then I log in as "Catrobat3"
    And I should be logged in
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait 500 milliseconds
    Then I should see text matching "Catrobat2 is now following you."
    And the element "#all-notif" should be visible
    And the element "#follow-notif" should be visible
    And the element "#reaction-notif" should be visible
    And the element "#comment-notif" should be visible
    And the element "#remix-notif" should be visible
    And I click "#follow-notif"
    And I wait for AJAX to finish
    And I wait 500 milliseconds
    Then I should see text matching "Catrobat2 is now following you."

  Scenario: Follower pictures load lazily, so the hidden followers tab costs no downloads
    Given there are followers:
      | name      | following |
      | Catrobat2 | Catrobat  |
      | Catrobat  | Catrobat2 |
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#tab-followers"
    And I wait for the element ".follower-item__avatar img" to be visible
    Then the element ".follower-item__avatar img" should have a attribute "loading" with value "lazy"

  Scenario: Following someone in another user's Followers tab leaves the profile header button unchanged
    Given there are followers:
      | name      | following |
      | Catrobat3 | Catrobat2 |
    And I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/user/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element ".profile-follow" should be visible
    And the element ".profile-follows" should not be visible
    When I click "#tab-followers"
    And I wait for the element ".follower-item-3 .follow-btn" to be visible
    And I click ".follower-item-3 .follow-btn"
    And I wait for AJAX to finish
    Then I wait for the element ".follower-item-3 .unfollow-btn" to be visible
    And the element ".profile-follow" should be visible
    And the element ".profile-follows" should not be visible

  Scenario: Unfollowing someone in another user's Followers tab leaves the profile header button unchanged
    Given there are followers:
      | name      | following |
      | Catrobat  | Catrobat2 |
      | Catrobat  | Catrobat3 |
      | Catrobat3 | Catrobat2 |
    And I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/user/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And the element ".profile-follows" should be visible
    And the element ".profile-follow" should not be visible
    When I click "#tab-followers"
    And I wait for the element ".follower-item-3 .unfollow-btn" to be visible
    And I click ".follower-item-3 .unfollow-btn"
    And I wait for the element ".swal2-shown" to be visible
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then I wait for the element ".follower-item-3 .follow-btn" to be visible
    And the element ".profile-follows" should be visible
    And the element ".profile-follow" should not be visible

  Scenario: Your own card in another user's follower lists has no follow button
    Given there are followers:
      | name      | following |
      | Catrobat  | Catrobat2 |
      | Catrobat3 | Catrobat2 |
      | Catrobat2 | Catrobat  |
    And I log in as "Catrobat"
    And I should be logged in
    And I am on "/app/user/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#tab-followers"
    And I wait for the element ".follower-item-3 .follow-btn" to be visible
    Then the element ".follower-item-1" should be visible
    And the element ".follower-item-1 button" should not exist
    When I click "#tab-following"
    And I wait for the element ".following-item-1" to be visible
    Then the element ".following-item-1 button" should not exist
