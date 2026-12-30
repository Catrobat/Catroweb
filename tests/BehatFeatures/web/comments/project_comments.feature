@web @project_page
Feature: As a visitor I want to write, see and report comments.

  Background:
    Given there are users:
      | id | name      | admin |
      | 1  | Catrobat  | false |
      | 2  | OtherUser | false |
      | 3  | Admin     | true  |

    And there are projects:
      | id | name      | owned by  |
      | 1  | project 1 | Catrobat  |
      | 2  | project 2 | OtherUser |
      | 3  | project 3 | OtherUser |
      | 4  | project 4 | OtherUser |
      | 5  | project 5 | OtherUser |

    And there are comments:
      | id                                   | project_id | user_id | text | parent_id                            | is_deleted |
      | 00000000-0000-0000-0000-000000000001 | 1          | 1       | c1   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000002 | 2          | 2       | c2   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000003 | 2          | 2       | c3   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000004 | 2          | 2       | c4   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000005 | 2          | 1       | c5   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000006 | 2          | 1       | c6   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000007 | 2          | 1       | c7   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000008 | 2          | 1       | c8   |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000009 | 2          | 1       | c9   |  00000000-0000-0000-0000-000000000008 |            |
      | 00000000-0000-0000-0000-000000000010 | 2          | 1       | c10  |  00000000-0000-0000-0000-000000000008 |            |
      | 00000000-0000-0000-0000-000000000011 | 2          | 1       | c11  |  00000000-0000-0000-0000-000000000008 |            |
      | 00000000-0000-0000-0000-000000000012 | 4          | 2       | c12  |  NULL                                |            |
      | 00000000-0000-0000-0000-000000000013 | 4          | 2       | c13  |  00000000-0000-0000-0000-000000000012 |            |
      | 00000000-0000-0000-0000-000000000014 | 5          | 2       | c14  |  NULL                                |   true     |
      | 00000000-0000-0000-0000-000000000015 | 5          | 2       | c15  |  00000000-0000-0000-0000-000000000014 |            |
#      3 has no comments


  Scenario: There should be a commend section on every program page
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "Comments"
    And the element "#add-comment-button" should be visible
    And the element ".comments-login-hint" should not exist

  Scenario: A guest gets a login link instead of the comments and comes back to the project
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element "#project-comments" should contain "Log in to read and write comments"
    And the element "#add-comment-button" should not exist
    And the element "#comment-message" should not exist
    And the element ".single-comment" should not exist
    When I click "#project-comments .comments-login-hint"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    When I fill in "_username" with "OtherUser"
    And I fill in "_password" with "123456"
    And I press "Login"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the url should match "/app/project/1"
    And I wait for the element "#comments-wrapper" to contain "c1"

  Scenario: A user under 14 sees neither comments nor the login hint
    Given there are users:
      | id | name  | is_minor | consent_status | parent_email   |
      | 4  | Minor | true     | granted        | parent@test.at |
    And I log in as "Minor"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element "#project-comments" should not exist
    And the element ".comments-login-hint" should not exist
    And the element ".single-comment" should not exist

  Scenario: It should be possible to toggle the visibility of the post a comment container
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "Comments"
    And the element "#add-comment-button" should be visible
    But the element "#comment-cancel-button" should not be visible
    And the element "#user-comment-wrapper" should not be visible
    When I click "#add-comment-button"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element "#add-comment-button" should not be visible
    But the element "#comment-cancel-button" should be visible
    And the element "#user-comment-wrapper" should be visible

  Scenario: A comment draft is only restored on the project it was written for
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    And I click "#add-comment-button"
    And I wait for the element "#comment-message" to be visible
    And I write "draft for project 1" in textbox
    When I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 2"
    Then the element "#user-comment-wrapper" should not be visible
    And the element "#add-comment-button" should be visible
    When I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    Then the element "#user-comment-wrapper" should be visible

  Scenario: I should be able to write a comment when I am logged in
    Given I log in as "Catrobat"
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".single-comment" should not exist
    When I click "#add-comment-button"
    And I wait for AJAX to finish
    And I write "hello" in textbox
    And I wait for AJAX to finish
    And I click "#comment-post-button"
    And I wait for AJAX to finish
    Then I should see "hello"
    And the element ".single-comment" should be visible

  Scenario: I should be able to see existing comments
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c1"
    But I should not see "c2"

  Scenario: I should be able to see the number of replies that belong to a comment - comment with zero replies
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c1"
    And one of the "#comment-00000000-0000-0000-0000-000000000001 .comment-replies-count span" elements should contain "0"
    But I should not see "c2"

  Scenario: I should be able to see the number of replies that belong to a comment - comment with more than one reply
    Given I log in as "Catrobat"
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c8"
    And I should see "c7"
    And I should see "c6"
    And I should see "c5"
    And I should see "c4"

    And one of the ".comment-replies-count span" elements should contain "3"
    But I should not see "c3"
    And I should not see "c2"
    And I should not see "c9"
    And I should not see "c10"
    And I should not see "c11"

    When I scroll to the bottom of the page
    And I wait 500 milliseconds
    And I wait for AJAX to finish

    Then I should see "c3"
    And I should see "c2"
    But I should not see "c9"
    But I should not see "c10"
    But I should not see "c11"

  Scenario: I should be able to see the number of replies that belong to a comment - comment with one reply
    Given I log in as "Catrobat"
    And I am on "/app/project/4"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c12"
    And one of the "#comment-00000000-0000-0000-0000-000000000012 .comment-replies-count span" elements should contain "1"

  Scenario: I should be able to see the deleted comments, however, not their text.
    Given I log in as "Catrobat"
    And I am on "/app/project/5"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And one of the "#comment-00000000-0000-0000-0000-000000000014 .comment-text" elements should contain "**Deleted**"
    And one of the "#comment-00000000-0000-0000-0000-000000000014 .comment-replies-count span" elements should contain "1"

    And the element "#comment-00000000-0000-0000-0000-000000000014 .comment-reply-button" should not exist
    And the element ".comment-translation-button" should not exist
    And the element ".comment-report-button" should not exist
    And the element ".comment-delete-button" should not exist

  Scenario: I should not see any comments when there are none
    Given I log in as "Catrobat"
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".single-comment" should not exist

  Scenario: I should be able to see only the first 5 existing comments (order newest first) without scrolling
    Given I log in as "Catrobat"
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c8"
    And I should see "c7"
    And I should see "c6"
    And I should see "c5"
    And I should see "c4"
    But I should not see "c3"

  Scenario: I can't report my own comment
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".comment-report-button" should not exist

  Scenario: There should be a report dialog with category selection
    Given I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element "button#comment-report-button-00000000-0000-0000-0000-000000000001[type='button'][aria-label]" should exist
    And the element "button.comment-reply-button[type='button'][aria-label]" should exist
    When I click "#comment-report-button-00000000-0000-0000-0000-000000000001"
    And I wait 500 milliseconds
    Then I should see "Report"
    And the element "#report-category-value" should exist

  Scenario: When I am logged in as an admin, I should see a delete button
    Given I log in as "Admin"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    And I wait for the element ".comment-delete-button" to be visible
    Then the element ".comment-delete-button" should be visible

  Scenario: I should see a delete button only for my own comments when I am no admin
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    And I wait for the element ".single-comment" to be visible
    And I wait for the element ".comment-delete-button" to be visible
    Then the element ".comment-delete-button" should be visible
    When I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    And I wait for the element ".single-comment" to be visible
    Then the element ".comment-delete-button" should not exist

  Scenario: When I am logged in as an admin and I delete a comment it should be gone, but there should be a confirmation pop up
    Given I log in as "Admin"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c1"
    When I click ".comment-delete-button"
    And I wait for AJAX to finish
    Then I should see "Are you sure?"
    When I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then I should see "Deleted"
    When I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then I should not see "c1"

  Scenario: I should be able to write a comment when I am logged in and it should notify the owner
    Given I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I click "#add-comment-button"
    And I wait for AJAX to finish
    And I write "hello" in textbox
    And I wait for AJAX to finish
    When I click "#comment-post-button"
    And I wait for AJAX to finish
    Then I should see "hello"
    When I log in as "Catrobat"
    And I am on "/app/notifications"
    And I wait for AJAX to finish
    Then the element ".notification-item" should be visible
    And I should see "OtherUser"

  Scenario: I should be able to write a comment for my own program but I wont get a notification
    Given I log in as "Catrobat"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "project 1"
    And I click "#add-comment-button"
    And I wait for the element "#comment-message" to be visible
    And I write "hello" in textbox
    And I wait for AJAX to finish
    When I click "#comment-post-button"
    And I wait for AJAX to finish
    Then I should see "hello"
    When I am on "/app/notifications"
    Then the element "#catro-notification-1" should not exist

  Scenario: A reply written on the comment detail page should be saved under its parent comment
    Given I log in as "OtherUser"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000001"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click ".add-reply-button"
    And I write "my reply" in textbox
    And I click "#comment-post-button"
    And I wait for AJAX to finish
    Then I should see "my reply"
    When I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c1"
    And I should not see "my reply"
    And one of the "#comment-00000000-0000-0000-0000-000000000001 .comment-replies-count span" elements should contain "1"

  Scenario: A new reply on the comment detail page should be listed first, like after a reload
    Given I log in as "Catrobat"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000012"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#comment-00000000-0000-0000-0000-000000000013 .comment-reply-button"
    And I write "newest reply" in textbox
    And I click "#comment-post-button"
    Then I wait for the element "#comments-wrapper > .single-reply:first-child" to contain "newest reply"
    When I am on "/app/project/comment/00000000-0000-0000-0000-000000000012"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the "#comments-wrapper > .single-reply:first-child" element should contain "newest reply"

  Scenario: A reply to a reply on the comment detail page should stay under the comment of the page
    Given I log in as "Catrobat"
    And I am on "/app/project/comment/00000000-0000-0000-0000-000000000012"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#comment-00000000-0000-0000-0000-000000000013 .comment-reply-button"
    And I write "reply to a reply" in textbox
    And I click "#comment-post-button"
    And I wait for AJAX to finish
    Then I should see "reply to a reply"
    When I am on "/app/project/comment/00000000-0000-0000-0000-000000000012"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c13"
    And I should see "reply to a reply"

  Scenario: Comment detail offers reply controls without project actions
    Given I log in as "Catrobat"
    And I go to "/app/project/comment/00000000-0000-0000-0000-000000000001"
    And I wait for the page to be loaded
    Then the element "#top-app-bar__btn-report-project" should not exist
    And the element "#top-app-bar__btn-toggle-visibility" should not exist
    And the element "#top-app-bar__btn-share-page" should exist
    When I click ".add-reply-button"
    Then the element "#user-comment-wrapper" should be visible

  Scenario: A reply's own detail page hides both reply buttons
    Given I log in as "Catrobat"
    And I go to "/app/project/comment/00000000-0000-0000-0000-000000000013"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I should see "c13"
    And the element "#parent-comment-container .comment-reply-button" should not exist
    And the element ".add-reply-button" should not exist

  Scenario: A deleted comment's detail page hides reply buttons
    Given I log in as "Catrobat"
    And I go to "/app/project/comment/00000000-0000-0000-0000-000000000014"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element "#parent-comment-container .deleted-comment" should exist
    And the element "#comments-wrapper" should contain "c15"
    And the element "#parent-comment-container .comment-reply-button" should not exist
    And the element ".add-reply-button" should not exist
    And the element "#comments-wrapper .comment-reply-button" should not exist
