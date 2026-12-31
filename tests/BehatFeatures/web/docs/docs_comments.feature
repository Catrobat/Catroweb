@web @docs
Feature: Comments and tips below a docs page, moderated like every comment

  Background:
    Given the docs are synced from the test docs folder
    And there are admins:
      | id | name  | password |
      | 9  | Admin | 123456   |
    And there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | User2    |
    And there are comments:
      | id                                   | doc_path       | user_id | text       | upload_date         | parent_id                            |
      | 00000000-0000-0000-0000-000000000010 | tutorials/jump | 1       | jump tip   | 2013-01-01 12:00:00 |                                      |
      | 00000000-0000-0000-0000-000000000011 | tutorials/jump | 2       | jump reply | 2013-01-02 12:00:00 | 00000000-0000-0000-0000-000000000010 |

  Scenario: A logged-in user sees the comments of the page and its replies, in every language
    Given I log in as "User2"
    When I go to "/app/docs/tutorials/jump?locale=de_DE"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#comment-00000000-0000-0000-0000-000000000010" to contain "jump tip"
    And I should not see "jump reply"
    When I click "#comment-00000000-0000-0000-0000-000000000010 .comment-replies-button"
    And I wait for AJAX to finish
    Then I wait for the element "#comment-00000000-0000-0000-0000-000000000011" to contain "jump reply"

  Scenario: A guest gets a login link instead of the comments and comes back to the page
    When I go to "/app/docs/tutorials/jump"
    And I wait for the page to be loaded
    Then the element "#comments" should contain "Log in to read and write comments"
    And the element ".docs-comments__input" should not exist
    And I should not see "jump tip"
    When I click "#comments .comments-login-hint"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    When I fill in "_username" with "Catrobat"
    And I fill in "_password" with "123456"
    And I press "Login"
    And I wait for the page to be loaded
    Then the url should match "/app/docs/tutorials/jump"
    And I wait for the element ".docs-comments__list" to contain "jump tip"

  Scenario: A user under 14 sees neither comments nor the login hint
    Given there are users:
      | id | name  | is_minor | consent_status | parent_email   |
      | 3  | Minor | true     | granted        | parent@test.at |
    And I log in as "Minor"
    When I go to "/app/docs/tutorials/jump"
    And I wait for the page to be loaded
    Then the element "#comments" should not exist
    And the element ".comments-login-hint" should not exist
    And I should not see "jump tip"

  Scenario: A logged-in user comments and replies
    Given I log in as "User2"
    And I wait for the element "#home-projects" to be visible
    When I go to "/app/docs/tutorials/jump"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I fill in the element ".docs-comments__input" with "my new tip"
    And I click ".docs-comments__send"
    And I wait for AJAX to finish
    Then I wait for the element ".docs-comments__list" to contain "my new tip"
    When I click "#comment-00000000-0000-0000-0000-000000000010 .comment-reply-button"
    And I fill in the element ".docs-comments__input" with "my reply"
    And I activate the button ".docs-comments__send"
    And I wait for AJAX to finish
    Then I wait for the element "#comment-00000000-0000-0000-0000-000000000010 .docs-comments__replies" to contain "my reply"
    And the element "#comment-00000000-0000-0000-0000-000000000010 .comment-replies-button" should contain "2"
    When I click "#comment-00000000-0000-0000-0000-000000000010 .comment-replies-button"
    And I wait for the element "#comment-00000000-0000-0000-0000-000000000010 .docs-comments__replies" to contain "jump reply"
    Then I should see 2 "#comment-00000000-0000-0000-0000-000000000010 .single-reply"
    And the element "#comment-00000000-0000-0000-0000-000000000010 .single-reply:last-child" should contain "my reply"

  Scenario: A reader reports a comment into the moderation queue
    Given I log in as "User2"
    When I go to "/app/docs/tutorials/jump"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#comment-00000000-0000-0000-0000-000000000010" to contain "jump tip"
    And I click "#comment-00000000-0000-0000-0000-000000000010 .comment-report-button"
    And I wait 500 milliseconds
    And I click ".report-dialog__option[data-report-category='spam']"
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then I wait for the element ".swal2-popup" to contain "Your report has been submitted."
    And moderation reports for "comment" "00000000-0000-0000-0000-000000000010" should all have state "new"

  Scenario: An admin hides the reported comment and it leaves the page
    Given there are moderation reports:
      | id                                   | reporter | content_type | content_id                           | category | state | created_at          |
      | 00000000-0000-0000-0000-000000000401 | User2    | comment      | 00000000-0000-0000-0000-000000000010 | spam     | new   | 2024-01-01 10:00:00 |
    And I log in as "Admin" with the password "123456"
    And I am on "/admin/moderation/report/list"
    And I wait for the page to be loaded
    When I fill in "message" with "Please keep tips on topic"
    And I click on the button named "Hide + warn"
    And I wait for the page to be loaded
    Then moderation report "00000000-0000-0000-0000-000000000401" should have state "accepted"
    And the comment "00000000-0000-0000-0000-000000000010" should be hidden
    When I go to "/app/docs/tutorials/jump"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element "#comment-00000000-0000-0000-0000-000000000010" should not exist

  Scenario: A deleted comment on a docs page hides its reply button
    Given there are comments:
      | id                                   | doc_path       | user_id | text        | upload_date         | is_deleted |
      | 00000000-0000-0000-0000-000000000012 | tutorials/jump | 2       | old deleted | 2013-01-03 12:00:00 | true       |
    And I log in as "User2"
    When I go to "/app/docs/tutorials/jump"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#comment-00000000-0000-0000-0000-000000000012" to contain "**Deleted**"
    And the element "#comment-00000000-0000-0000-0000-000000000012 .comment-reply-button" should not exist
    And the element "#comment-00000000-0000-0000-0000-000000000010 .comment-reply-button" should exist

  Scenario: A suspended user is told why their comment cannot be deleted
    Given there are users:
      | id | name      | profile_hidden |
      | 3  | Suspended | true           |
    And there are comments:
      | id                                   | doc_path       | user_id | text    | upload_date         |
      | 00000000-0000-0000-0000-000000000012 | tutorials/jump | 3       | old tip | 2013-01-03 12:00:00 |
    And I log in as "Suspended"
    When I go to "/app/docs/tutorials/jump"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#comment-00000000-0000-0000-0000-000000000012" to contain "old tip"
    And I click "#comment-00000000-0000-0000-0000-000000000012 .comment-delete-button"
    And I wait 500 milliseconds
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then I wait for the element ".swal2-popup" to contain "Your account has been suspended"
    And the element "#comment-00000000-0000-0000-0000-000000000012 .comment-delete-button" should exist
