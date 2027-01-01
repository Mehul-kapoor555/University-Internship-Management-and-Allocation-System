"""
Shared config for all engines. Edit this ONE file if your MySQL setup changes.
Keep the same values as includes/db.php on the PHP side.
"""

DB_CONFIG = {
    'host': 'localhost',
    'user': 'root',
    'password': 'mehul2003',
    'database': 'internship_system',
    'charset': 'utf8mb4',
}


# ============================================================
# ELIGIBILITY
# ============================================================

# The faculty-wide credit floor. One number, one place.
#
# An offer used to be able to set its own `min_cfu`, so the same student was
# eligible for one placement and not another on a rule the poster had typed in
# by hand. That column still exists in the schema -- old offers would be
# unreadable without it -- but nothing decides anything with it now. Every
# offer uses this value.
#
# A student below this sees every offer, all of them in the ineligible list,
# and can apply to none.
#
# NOT DUPLICATED IN PHP, DELIBERATELY. No PHP file gates on credits: the
# engine writes its verdict into `eligibility` and the pages read that. If a
# page ever needs the number itself, add it here and read it from here -- a
# second copy in a template is how the two quietly stop agreeing.
MIN_CFU = 90


# Proficiency ordering (higher = better).
#
# Why this exists: an offer asking for Docker at 'intermediate' has to be
# compared against a student holding it at 'advanced'. Comparing the words does
# not work -- 'advanced' sorts BEFORE 'intermediate' -- so the levels become
# numbers and 3 >= 2 answers the question.
#
# This used to be declared separately in recommendation_engine.py,
# applicant_ranking_engine.py and the swap engine, and the three had already
# drifted: the swap engine carried a fourth level, 'expert'. That was harmless only
# because migration 002 narrowed `student_skills.proficiency` to these three,
# so no student row could hold it.
#
# It matters more now than it did. This ladder used to move a score; under the
# new rule it decides whether a student may apply at all, and two copies
# disagreeing means one page says "you are missing Docker" while another offers
# an Apply button.
PROF_RANK = {'beginner': 1, 'intermediate': 2, 'advanced': 3}
