use laravel::db::{AnyTransaction, Driver};

/// Allows audited application-level deletion of mistaken `skill_assessments` rows
/// ONLY when the transaction explicitly opts in via `SET LOCAL epms.allow_skill_delete = 'on'`.
/// Raw SQL `DELETE FROM skill_assessments` without the session flag continues to fail
/// to preserve audit immutability guarantees.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    if matches!(tx.driver(), Driver::Postgres) {
        tx.query(
            "CREATE OR REPLACE FUNCTION guard_skill_assessments_immutability()
             RETURNS trigger AS $$
             BEGIN
                 IF TG_OP = 'DELETE' THEN
                     IF current_setting('epms.allow_skill_delete', true) = 'on' THEN
                         RETURN OLD;
                     END IF;
                     RAISE EXCEPTION 'skill_assessments records are immutable and cannot be deleted';
                 END IF;
                 IF TG_OP = 'UPDATE' THEN
                     IF OLD.employee_id IS DISTINCT FROM NEW.employee_id
                        OR OLD.skill_category_id IS DISTINCT FROM NEW.skill_category_id
                        OR OLD.assessor_id IS DISTINCT FROM NEW.assessor_id
                        OR OLD.assessment_date IS DISTINCT FROM NEW.assessment_date
                        OR OLD.previous_level IS DISTINCT FROM NEW.previous_level
                        OR OLD.new_level IS DISTINCT FROM NEW.new_level
                        OR OLD.previous_score IS DISTINCT FROM NEW.previous_score
                        OR OLD.new_score IS DISTINCT FROM NEW.new_score THEN
                         RAISE EXCEPTION 'skill_assessments core history columns are immutable';
                     END IF;
                     IF OLD.verification_status <> 'pending' AND OLD.verification_status IS DISTINCT FROM NEW.verification_status THEN
                         RAISE EXCEPTION 'skill_assessments verification_status cannot be altered after decision';
                     END IF;
                 END IF;
                 RETURN NEW;
             END;
             $$ LANGUAGE plpgsql",
        )
        .statement()
        .await?;
    }

    Ok(())
}
