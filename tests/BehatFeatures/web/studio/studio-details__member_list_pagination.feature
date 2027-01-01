@web @studio
Feature: The members list of a studio can be loaded page by page

  Background:
    Given there are users:
      | id | name        |
      | 1  | StudioAdmin |
    And there are studios:
      | id | name      | is_public |
      | 1  | BigStudio | true      |
    And there are studio users:
      | user        | studio_id | role  |
      | StudioAdmin | 1         | admin |

  Scenario: Members beyond the first page are shown after loading more
    Given there are 50 members in the studio "BigStudio"
    And I log in as "StudioAdmin"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the ".member_count" element should contain "51"
    When I click ".studio-detail__header__details__button--member"
    Then I wait for the element "#studioDetailMembersList" to contain "Member49"
    And I should see 50 ".member__list-entry"
    And I should not see "Member50"
    And the element "#studioDetailMembersListLoadMore" should be visible
    When I click "#studioDetailMembersListLoadMore"
    Then I wait for the element "#studioDetailMembersList" to contain "Member50"
    And I should see 51 ".member__list-entry"
    And the element "#studioDetailMembersListLoadMore" should not be visible
    When I click ".member__list-entry:nth-child(51) .member__list-entry__admin-button"
    Then I wait for the element ".member__list-entry:nth-child(51) .member__list-entry__admin-button__ban" to be visible

  Scenario: No button to load more is shown when all members fit on one page
    Given there are 49 members in the studio "BigStudio"
    And I log in as "StudioAdmin"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click ".studio-detail__header__details__button--member"
    Then I wait for the element "#studioDetailMembersList" to contain "Member49"
    And I should see 50 ".member__list-entry"
    And the element "#studioDetailMembersListLoadMore" should not be visible
