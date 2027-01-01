@web @studio
Feature: Pending join requests of a studio can be loaded page by page

  Background:
    Given there are users:
      | id | name        |
      | 1  | StudioAdmin |
    And there are studios:
      | id | name      | is_public |
      | 1  | BigStudio | false     |
    And there are studio users:
      | user        | studio_id | role  |
      | StudioAdmin | 1         | admin |

  Scenario: Pending join requests beyond the first page are shown after loading more
    Given there are 51 pending join requests for the studio "BigStudio"
    And I log in as "StudioAdmin"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the "#join-requests-badge" element should contain "51"
    When I click ".studio-detail__header__details__button--join-requests"
    Then I wait for the element "#studioDetailJoinRequestsList" to contain "Requester50"
    And I should see 50 "#studioDetailJoinRequestsList .member__list-entry"
    And I should not see "Requester51"
    And the element "#studioDetailJoinRequestsListLoadMore" should be visible
    When I click "#studioDetailJoinRequestsListLoadMore"
    Then I wait for the element "#studioDetailJoinRequestsList" to contain "Requester51"
    And I should see 51 "#studioDetailJoinRequestsList .member__list-entry"
    And the element "#studioDetailJoinRequestsListLoadMore" should not be visible

  Scenario: No button to load more is shown when all pending join requests fit on one page
    Given there are 50 pending join requests for the studio "BigStudio"
    And I log in as "StudioAdmin"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the "#join-requests-badge" element should contain "50"
    When I click ".studio-detail__header__details__button--join-requests"
    Then I wait for the element "#studioDetailJoinRequestsList" to contain "Requester50"
    And I should see 50 "#studioDetailJoinRequestsList .member__list-entry"
    And the element "#studioDetailJoinRequestsListLoadMore" should not be visible
